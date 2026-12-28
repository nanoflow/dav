<?php
declare(strict_types=1);

namespace AdmidioPlugin\Dav;

use PDOException;

/**
 * Snapshot store for RFC 6578 WebDAV sync tokens.
 *
 * Admidio is the source of truth and has no DAV change journal. A sync token therefore identifies
 * a snapshot of the resources (URI => ETag) that the requesting user saw for one collection. The
 * token itself is the SHA-256 hash of that map, so an unchanged collection always has the same
 * token. When a client reports with an older token, the backend computes the current map and this
 * class diffs it against the stored snapshot of the old token.
 *
 * Snapshots are kept per organization, user and collection because the projection is filtered by
 * the rights of the requesting user. A snapshot is stored when its token is issued through a
 * property request and whenever a sync report returns it, so tokens advertised by PROPFIND or
 * getctag stay valid for incremental reports. Snapshots expire after 30 days without being used;
 * expired tokens are rejected with the invalid-sync-token precondition, which makes the client
 * start over with an initial sync.
 */
class SyncState
{
    /**
     * Collection type of a CalDAV calendar.
     */
    public const TYPE_CALENDAR = 'calendar';

    /**
     * Collection type of a CardDAV address book.
     */
    public const TYPE_ADDRESSBOOK = 'addressbook';

    /**
     * Number of seconds a snapshot is kept without being used or issued again.
     */
    public const RETENTION_SECONDS = 2592000;

    /**
     * Minimum interval between two timestamp refreshes of the same snapshot. Polling clients
     * therefore do not cause a write on every sync-token or getctag request.
     */
    private const REFRESH_INTERVAL_SECONDS = 86400;

    /**
     * Operation of a resource that was added to the collection.
     */
    private const OPERATION_ADD = 1;

    /**
     * Operation of a resource whose content changed.
     */
    private const OPERATION_MODIFY = 2;

    /**
     * Operation of a resource that was removed from the collection.
     */
    private const OPERATION_DELETE = 3;

    /**
     * The database table name of the plugin sync snapshots without a prefix.
     */
    private const TABLE = 'plugin_dav_sync';

    /**
     * Compute the sync token of a resource map.
     *
     * The map is sorted by URI so the token does not depend on the order in which a backend
     * happened to build its resource list.
     *
     * @param array<string,string> $resources Map of resource URI to ETag
     * @return string 64 character SHA-256 token
     */
    public static function createToken(array $resources): string
    {
        return hash('sha256', (string)json_encode(self::canonicalResources($resources), JSON_THROW_ON_ERROR));
    }

    /**
     * Return the current sync token of a collection and persist its snapshot.
     *
     * Property requests and getctag advertise this token, and a client may later send it in a
     * sync-collection report without having performed an initial sync first. Storing the snapshot
     * here ensures that such a token is accepted when the collection changes afterwards.
     *
     * @param string $type Collection type, one of the TYPE_* constants
     * @param string $collectionId Identifier of the address book or calendar
     * @param array<string,string> $resources Current map of resource URI to ETag
     * @return string The current sync token
     */
    public function getToken(string $type, string $collectionId, array $resources): string
    {
        $resources = self::canonicalResources($resources);
        $token = self::createToken($resources);
        $this->storeSnapshot($type, $collectionId, $token, $resources);

        return $token;
    }

    /**
     * Return the changes between the snapshot of the given sync token and the current resources.
     *
     * A null or empty token requests the initial sync: every current resource is reported as
     * added against an empty snapshot. An unknown or expired token returns null, which sabre
     * answers with the DAV:valid-sync-token precondition. If a limit is supplied and not all
     * changes fit into it, both the initial and incremental paths are truncated together with a
     * token whose snapshot contains exactly the returned changes, as required by RFC 6578
     * section 3.6.
     *
     * @param string $type Collection type, one of the TYPE_* constants
     * @param string $collectionId Identifier of the address book or calendar
     * @param string|null $syncToken Token supplied by the client, or null for the initial sync
     * @param array<string,string> $resources Current map of resource URI to ETag
     * @param int|null $limit Maximum number of changed resources the client asked for
     * @return array{syncToken:string,added:array<int,string>,modified:array<int,string>,deleted:array<int,string>,result_truncated?:bool}|null
     */
    public function getChanges(string $type, string $collectionId, ?string $syncToken, array $resources, ?int $limit = null): ?array
    {
        $resources = self::canonicalResources($resources);
        $currentToken = self::createToken($resources);

        if ($syncToken === null || $syncToken === '') {
            $previousResources = array();
        } else {
            $previousResources = $this->loadSnapshot($type, $collectionId, $syncToken);
            if ($previousResources === null) {
                return null;
            }
        }

        $operations = array();
        foreach ($resources as $uri => $etag) {
            if (!array_key_exists($uri, $previousResources)) {
                $operations[$uri] = self::OPERATION_ADD;
            } elseif ($previousResources[$uri] !== $etag) {
                $operations[$uri] = self::OPERATION_MODIFY;
            }
        }
        foreach ($previousResources as $uri => $etag) {
            if (!array_key_exists($uri, $resources)) {
                $operations[$uri] = self::OPERATION_DELETE;
            }
        }
        ksort($operations, SORT_STRING);

        $resultTruncated = false;
        $resultToken = $currentToken;
        if ($limit !== null && $limit > 0 && count($operations) > $limit) {
            $resultTruncated = true;
            $selectedOperations = array_slice($operations, 0, $limit, true);
            $partialResources = $previousResources;
            foreach ($selectedOperations as $uri => $operation) {
                if (array_key_exists($uri, $resources)) {
                    $partialResources[$uri] = $resources[$uri];
                } else {
                    unset($partialResources[$uri]);
                }
            }
            $partialResources = self::canonicalResources($partialResources);
            $resultToken = self::createToken($partialResources);
            $this->storeSnapshot($type, $collectionId, $resultToken, $partialResources);
            $operations = $selectedOperations;
        } else {
            $this->storeSnapshot($type, $collectionId, $resultToken, $resources);
        }

        $result = array(
            'syncToken' => $resultToken,
            'added' => array(),
            'modified' => array(),
            'deleted' => array(),
        );
        if ($resultTruncated) {
            $result['result_truncated'] = true;
        }

        foreach ($operations as $uri => $operation) {
            if ($operation === self::OPERATION_ADD) {
                $result['added'][] = (string)$uri;
            } elseif ($operation === self::OPERATION_MODIFY) {
                $result['modified'][] = (string)$uri;
            } else {
                $result['deleted'][] = (string)$uri;
            }
        }

        return $result;
    }

    /**
     * Normalize a resource map into the canonical sorted form used by snapshots and tokens.
     *
     * @param array<string,string> $resources Map of resource URI to ETag
     * @return array<string,string> Sorted map with string keys and string ETags
     */
    private static function canonicalResources(array $resources): array
    {
        $canonical = array();
        foreach ($resources as $uri => $etag) {
            $canonical[(string)$uri] = (string)$etag;
        }
        ksort($canonical, SORT_STRING);

        return $canonical;
    }

    /**
     * Read a stored snapshot for a sync token of the current user and organization.
     *
     * Snapshots older than the retention period are treated as absent, even if their row has not
     * been removed by cleanup yet.
     *
     * @param string $type Collection type
     * @param string $collectionId Identifier of the collection
     * @param string $syncToken Sync token whose snapshot is requested
     * @return array<string,string>|null Snapshot resources, or null if the token is unknown or expired
     */
    private function loadSnapshot(string $type, string $collectionId, string $syncToken): ?array
    {
        global $gDb;

        $sql = 'SELECT sync_resources
                  FROM ' . $this->getTableName() . '
                 WHERE sync_org_id = ?
                   AND sync_usr_id = ?
                   AND sync_collection_type = ?
                   AND sync_collection_id = ?
                   AND sync_token = ?
                   AND sync_timestamp_create >= ?';
        $statement = $gDb->queryPrepared($sql, array(
            $this->getOrganizationId(),
            $this->getUserId(),
            $type,
            $collectionId,
            $syncToken,
            $this->getRetentionCutoff()
        ), false);
        if ($statement === false) {
            return null;
        }

        $json = $statement->fetchColumn();
        if ($json === false || $json === null) {
            return null;
        }

        $resources = json_decode((string)$json, true);
        if (!is_array($resources)) {
            return null;
        }

        return self::canonicalResources($resources);
    }

    /**
     * Store or refresh a snapshot for a sync token and remove expired snapshots everywhere.
     *
     * An existing snapshot is only touched after REFRESH_INTERVAL_SECONDS, so an unchanged
     * polling request causes no write and no global cleanup. The cleanup is global on purpose:
     * snapshots of removed users or collections must not stay behind forever.
     *
     * @param string $type Collection type
     * @param string $collectionId Identifier of the collection
     * @param string $syncToken Sync token identifying the snapshot
     * @param array<string,string> $resources Resource map to store
     * @return void
     */
    private function storeSnapshot(string $type, string $collectionId, string $syncToken, array $resources): void
    {
        global $gDb;

        $tableName = $this->getTableName();
        $now = (string)DATETIME_NOW;
        $keyParams = array(
            $this->getOrganizationId(),
            $this->getUserId(),
            $type,
            $collectionId,
            $syncToken
        );

        $existingRow = $this->findSnapshotRow($type, $collectionId, $syncToken);
        if ($existingRow !== null) {
            $this->touchSnapshotIfDue($existingRow, $now);

            return;
        }

        $sql = 'INSERT INTO ' . $tableName . '
                       (sync_org_id, sync_usr_id, sync_collection_type, sync_collection_id,
                        sync_token, sync_resources, sync_timestamp_create)
                VALUES (?, ?, ?, ?, ?, ?, ?)';
        $insertParams = array_merge($keyParams, array(
            (string)json_encode(self::canonicalResources($resources), JSON_THROW_ON_ERROR),
            $now
        ));
        // A false result can mean another request stored the same deterministic snapshot concurrently.
        $result = $gDb->queryPrepared($sql, $insertParams, false);

        if ($result === false) {
            $existingRow = $this->findSnapshotRow($type, $collectionId, $syncToken);
            if ($existingRow === null) {
                throw new PDOException('The DAV sync snapshot could not be stored.');
            }
            $this->touchSnapshotIfDue($existingRow, $now);

            return;
        }

        $this->cleanupExpiredSnapshots();
    }

    /**
     * Refresh the timestamp of an existing snapshot if the refresh interval has elapsed.
     *
     * @param array{sync_id:int,sync_timestamp_create:string} $row Stored snapshot row
     * @param string $now Current timestamp in database format
     * @return void
     */
    private function touchSnapshotIfDue(array $row, string $now): void
    {
        global $gDb;

        $nowTimestamp = strtotime($now);
        $lastUsedTimestamp = strtotime($row['sync_timestamp_create']);
        if ($nowTimestamp !== false
            && $lastUsedTimestamp !== false
            && ($nowTimestamp - $lastUsedTimestamp) < self::REFRESH_INTERVAL_SECONDS) {
            return;
        }

        $sql = 'UPDATE ' . $this->getTableName() . '
                   SET sync_timestamp_create = ?
                 WHERE sync_id = ?';
        $gDb->queryPrepared($sql, array($now, $row['sync_id']), false);
        $this->cleanupExpiredSnapshots();
    }

    /**
     * Find the database row of a stored snapshot, including expired rows.
     *
     * @param string $type Collection type
     * @param string $collectionId Identifier of the collection
     * @param string $syncToken Sync token identifying the snapshot
     * @return array{sync_id:int,sync_timestamp_create:string}|null Snapshot row, or null if none exists
     */
    private function findSnapshotRow(string $type, string $collectionId, string $syncToken): ?array
    {
        global $gDb;

        $sql = 'SELECT sync_id, sync_timestamp_create
                  FROM ' . $this->getTableName() . '
                 WHERE sync_org_id = ?
                   AND sync_usr_id = ?
                   AND sync_collection_type = ?
                   AND sync_collection_id = ?
                   AND sync_token = ?';
        $statement = $gDb->queryPrepared($sql, array(
            $this->getOrganizationId(),
            $this->getUserId(),
            $type,
            $collectionId,
            $syncToken
        ), false);
        if ($statement === false) {
            return null;
        }

        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return array(
            'sync_id' => (int)$row['sync_id'],
            'sync_timestamp_create' => (string)$row['sync_timestamp_create']
        );
    }

    /**
     * Delete snapshots that have not been used or issued within the retention period.
     *
     * @return void
     */
    private function cleanupExpiredSnapshots(): void
    {
        global $gDb;

        $sql = 'DELETE FROM ' . $this->getTableName() . '
                 WHERE sync_timestamp_create < ?';
        $gDb->queryPrepared($sql, array($this->getRetentionCutoff()), false);
    }

    /**
     * The timestamp before which snapshots are considered expired.
     *
     * @return string Cutoff timestamp in database format
     */
    private function getRetentionCutoff(): string
    {
        return date('Y-m-d H:i:s', (int)strtotime((string)DATETIME_NOW) - self::RETENTION_SECONDS);
    }

    /**
     * The id of the organization in whose context the DAV request runs.
     *
     * @return int Organization id, or 0 when no organization context is set
     */
    private function getOrganizationId(): int
    {
        return (int)($GLOBALS['gCurrentOrgId'] ?? 0);
    }

    /**
     * The id of the authenticated DAV user.
     *
     * @return int User id, or 0 when no user context is set
     */
    private function getUserId(): int
    {
        return (int)($GLOBALS['gCurrentUserId'] ?? 0);
    }

    /**
     * The prefixed table name of the sync snapshot table.
     *
     * @return string Fully qualified table name
     */
    private function getTableName(): string
    {
        return TABLE_PREFIX . '_' . self::TABLE;
    }
}
