<?php
/**
 * Unit tests for the DAV backend helper trait.
 *
 * @copyright nanoflow
 * @see https://github.com/nanoflow/dav
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */

namespace AdmidioPlugin\Dav\Tests\Unit;

use Admidio\Tests\Support\AdmidioTestCase;
use AdmidioPlugin\Dav\BackendFunctions;

require_once dirname(__DIR__, 2) . '/src/BackendFunctions.php';

class BackendFunctionsTest extends AdmidioTestCase
{
    /**
     * Expose the protected trait helpers without touching a database.
     * @return object
     */
    private function backend()
    {
        return new class {
            use BackendFunctions;

            /**
             * @param string $principalUri
             * @return string
             */
            public function loginName(string $principalUri): string
            {
                return $this->getLoginNameFromPrincipalUri($principalUri);
            }

            /**
             * @param string $value
             * @return string
             */
            public function decode(string $value): string
            {
                return $this->decodeHtmlEntities($value);
            }
        };
    }

    /**
     * Test the login name extraction from principal paths.
     *
     * @testdox A principal path is reduced to its login name
     */
    public function testLoginNameFromPrincipalUri(): void
    {
        $backend = $this->backend();

        $this->assertSame('alice', $backend->loginName('principals/alice'));
        $this->assertSame('alice', $backend->loginName('/principals/alice'));
        $this->assertSame('alice', $backend->loginName('principals/alice/calendar'));
        $this->assertSame('', $backend->loginName('principals'));
        $this->assertSame('', $backend->loginName(''));
    }

    /**
     * Test the HTML entity decoding used for legacy database values.
     *
     * @testdox Legacy HTML entities are decoded for DAV clients
     */
    public function testDecodeHtmlEntities(): void
    {
        $backend = $this->backend();

        $this->assertSame('Müller', $backend->decode('M&uuml;ller'));
        $this->assertSame('A & B', $backend->decode('A &amp; B'));
        $this->assertSame('“quoted”', $backend->decode('&ldquo;quoted&rdquo;'));
        $this->assertSame('plain text', $backend->decode('plain text'));
        $this->assertSame('', $backend->decode(''));
    }
}
