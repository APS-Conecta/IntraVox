<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Sanitize;

use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use PHPUnit\Framework\TestCase;

class UrlSanitizerTest extends TestCase {
    private UrlSanitizer $sanitizer;

    protected function setUp(): void {
        parent::setUp();
        $this->sanitizer = new UrlSanitizer();
    }

    public function testAcceptsHttpsUrl(): void {
        $this->assertSame('https://example.com/page', $this->sanitizer->sanitize('https://example.com/page'));
    }

    public function testAcceptsHttpUrl(): void {
        $this->assertSame('http://example.com/', $this->sanitizer->sanitize('http://example.com/'));
    }

    public function testAcceptsRelativePath(): void {
        $this->assertSame('/internal/page', $this->sanitizer->sanitize('/internal/page'));
    }

    public function testAcceptsHashAnchor(): void {
        $this->assertSame('#section', $this->sanitizer->sanitize('#section'));
    }

    public function testAcceptsMailtoScheme(): void {
        $this->assertSame('mailto:office@example.com', $this->sanitizer->sanitize('mailto:office@example.com'));
    }

    public function testAcceptsMailtoWithSubject(): void {
        // FILTER_SANITIZE_URL preserves "+", "?", "&", "=" in the local part / querystring.
        $this->assertSame(
            'mailto:rik+tag@example.nl?subject=Hi',
            $this->sanitizer->sanitize('mailto:rik+tag@example.nl?subject=Hi')
        );
    }

    public function testAcceptsTelScheme(): void {
        $this->assertSame('tel:+31612345678', $this->sanitizer->sanitize('tel:+31612345678'));
    }

    public function testAcceptsSmsScheme(): void {
        $this->assertSame('sms:+31612345678', $this->sanitizer->sanitize('sms:+31612345678'));
    }

    public function testAcceptsSchemeCaseInsensitively(): void {
        $this->assertSame('MailTo:foo@example.com', $this->sanitizer->sanitize('MailTo:foo@example.com'));
    }

    public function testRejectsJavascriptScheme(): void {
        $this->assertSame('', $this->sanitizer->sanitize('javascript:alert(1)'));
    }

    public function testRejectsXmppScheme(): void {
        // xmpp is safe in principle but deliberately excluded from the
        // default allowlist — add per-need with explicit review.
        $this->assertSame('', $this->sanitizer->sanitize('xmpp:room@conference.example.com'));
    }

    public function testRejectsFileScheme(): void {
        $this->assertSame('', $this->sanitizer->sanitize('file:///etc/passwd'));
    }

    public function testRejectsDataUri(): void {
        $this->assertSame('', $this->sanitizer->sanitize('data:text/html;base64,PHNjcmlwdD4='));
    }

    public function testRejectsBareDomain(): void {
        // "example.com" without scheme is not a valid relative path either.
        $this->assertSame('', $this->sanitizer->sanitize('example.com'));
    }

    public function testReturnsEmptyForEmptyInput(): void {
        $this->assertSame('', $this->sanitizer->sanitize(''));
    }

    /** @return array<string, array{string, string}> */
    public static function addressesOutsideAscii(): array {
        return [
            'path' => ['/pedir-días', '/pedir-d%C3%ADas'],
            'query and anchor' => ['https://example.com/a?q=ñandú#día', 'https://example.com/a?q=%C3%B1and%C3%BA#d%C3%ADa'],
            'already encoded' => ['/pedir-d%C3%ADas', '/pedir-d%C3%ADas'],
            'half encoded' => ['/d%C3%ADas/año', '/d%C3%ADas/a%C3%B1o'],
            'mail subject' => ['mailto:office@example.com?subject=Días', 'mailto:office@example.com?subject=D%C3%ADas'],
            // A browser reads the encoded host as xn--espaa-rta.example; without the letter it is another host.
            'host' => ['https://españa.example/', 'https://espa%C3%B1a.example/'],
            'not UTF-8' => ["/d\xEDas", '/d%EDas'],
            'no-break space in a file name' => ["/Acta\u{A0}1.pdf", '/Acta%C2%A01.pdf'],
            'invisible characters around a pasted address' => ["\u{FEFF}\u{A0}https://example.com/a\u{A0}\u{200B}", 'https://example.com/a'],
            'invisible characters in a phone number' => ["tel:\u{202A}+56\u{A0}9\u{A0}1234\u{202C}", 'tel:+5691234'],
            'message to a phone' => ["sms:+56\u{A0}9?body=Días", 'sms:+569?body=D%C3%ADas'],
        ];
    }

    /** @dataProvider addressesOutsideAscii */
    public function testEncodesWhatIsOutsideAsciiOnce(string $url, string $expected): void {
        $this->assertSame($expected, $this->sanitizer->sanitize($url));
        $this->assertSame($expected, $this->sanitizer->sanitize($expected), 'a second save changes nothing');
    }

    public function testEncodesASpaceInsideAnAddress(): void {
        $this->assertSame('/a%20b', $this->sanitizer->sanitize('/a b'));
        $this->assertSame('/index.php/s?q=a%20b', $this->sanitizer->sanitize('/index.php/s?q=a b'));
        $this->assertSame('tel:+5691234', $this->sanitizer->sanitize('tel:+56 9 1234'));
        $this->assertSame('/%20/host', $this->sanitizer->sanitize('/ /host'));
    }

    /** @return array<string, array{string}> */
    public static function hiddenSchemes(): array {
        return [
            'accent after the scheme' => ['javascript:alert("día")'],
            'space inside the scheme' => ['java script:alert(1)'],
            'accent in the scheme' => ['jávascript:alert(1)'],
            'no-break space before the scheme' => ["\u{A0}javascript:alert(1)"],
            'no-break space inside the scheme' => ["java\u{A0}script:alert(1)"],
            'zero-width space inside the scheme' => ["java\u{200B}script:alert(1)"],
            'full-width letters' => ['ｊａｖａｓｃｒｉｐｔ:alert(1)'],
            'full-width colon' => ['javascript：alert(1)'],
            'control character inside the scheme' => ["java\tscript:alert('í')"],
            'control and invisible characters before the scheme' => ["\x01\u{FEFF}\njavascript:alert(1)"],
            'byte that is not UTF-8' => ["\xA0javascript:alert(1)"],
            'encoded letter' => ['%6Aavascript:alert(1)'],
            'encoded colon' => ['javascript%3Aalert(1)'],
            'backslashes' => ['\\\\example.com\\día'],
            'data' => ['data:text/html,día'],
        ];
    }

    /** @dataProvider hiddenSchemes */
    public function testRejectsAnUnsafeSchemeHoweverItIsHidden(string $url): void {
        $this->assertSame('', $this->sanitizer->sanitize($url));
    }

    /** What is taken off or encoded never turns a path into another host. */
    public function testAPathWithAnInvisibleCharacterStaysAPath(): void {
        $this->assertSame('/%C2%A0/example.com', $this->sanitizer->sanitize("/\u{A0}/example.com"));
    }
}
