<?php

namespace GlobalPayments\Api\Tests\Unit\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\WpAccess\WpAccessUserAgent;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLUG-3916: WP Access User-Agent formatting. Fixed runtime and SDK versions
 * keep the results independent of the machine running the tests.
 */
class WpAccessUserAgentFormatterTest extends TestCase
{
    private const RT = '8.2.10';
    private const SDK = '14.9.0';
    private const BASE = 'PHP/8.2.10 Try (php;version=14.9.0)';

    private static function full(): WpAccessUserAgent
    {
        $ua = new WpAccessUserAgent();
        $ua->platformName = 'PrestaShop';
        $ua->platformVersion = '8.1.0';
        $ua->storeUrl = 'https://shop.example.com/checkout?x=1';
        $ua->pluginName = 'gp-prestashop';
        $ua->pluginVersion = '1.0.0';
        $ua->cmsName = 'PrestaShop';
        $ua->cmsVersion = '8.1.0';
        $ua->integrationType = 'Offsite';
        return $ua;
    }

    private static function ua(array $fields): WpAccessUserAgent
    {
        $ua = new WpAccessUserAgent();
        foreach ($fields as $name => $value) {
            $ua->{$name} = $value;
        }
        return $ua;
    }

    private function format(?WpAccessUserAgent $ua, string $env = Environment::TEST, string $sdk = self::SDK): string
    {
        return WpAccessUserAgentFormatter::format($ua, $env, self::RT, $sdk);
    }

    private function assertWellFormed(string $header): void
    {
        $this->assertStringNotContainsString('  ', $header);
        $this->assertSame(trim($header), $header);
        $this->assertStringStartsNotWith('(', $header);
        $this->assertStringNotContainsString('()', $header);
        $this->assertStringNotContainsString('//', $header);
        $this->assertSame(0, preg_match('/[\x00-\x1F\x7F-\xFF]/', $header));
    }

    public function testFullMetadataMatchesStoryExample(): void
    {
        $this->assertSame(
            'PrestaShop/8.1.0 (shop.example.com) gp-prestashop/1.0.0 PHP/8.2.10 PrestaShop/8.1.0 Offsite '
            . 'Try (php;version=14.9.0)',
            $this->format(self::full())
        );
    }

    public function testNoMetadataSendsRuntimeEnvironmentAndSdkOnly(): void
    {
        $this->assertSame(self::BASE, $this->format(null));
        $this->assertSame(self::BASE, $this->format(new WpAccessUserAgent()));
        $this->assertSame(self::BASE, $this->format(self::ua([
            'platformName' => '', 'platformVersion' => '', 'storeUrl' => '', 'pluginName' => '   ',
            'pluginVersion' => '', 'cmsName' => '', 'cmsVersion' => '', 'integrationType' => '',
        ])));
    }

    /**
     * @dataProvider environmentProvider
     */
    #[DataProvider('environmentProvider')]
    public function testEnvironmentLabel(string $environment, string $label): void
    {
        $this->assertSame('PHP/8.2.10 ' . $label . ' (php;version=14.9.0)', $this->format(null, $environment));
    }

    public static function environmentProvider(): array
    {
        return [
            'production' => [Environment::PRODUCTION, 'Live'],
            'test' => [Environment::TEST, 'Try'],
            'empty' => ['', 'Try'],
            'lowercase production' => ['production', 'Try'],
            'other' => ['QA', 'Try'],
        ];
    }

    public function testEmptySdkVersionGivesEmptyVersionComment(): void
    {
        $this->assertSame('PHP/8.2.10 Try (php;version=)', $this->format(null, Environment::TEST, ''));
    }

    /**
     * @dataProvider partialProvider
     */
    #[DataProvider('partialProvider')]
    public function testPartialMetadata(array $fields, string $expected): void
    {
        $header = $this->format(self::ua($fields));
        $this->assertSame($expected, $header);
        $this->assertWellFormed($header);
    }

    public static function partialProvider(): array
    {
        return [
            'platform name only' => [['platformName' => 'Name'], 'Name ' . self::BASE],
            'platform version only' => [['platformVersion' => '1.0'], self::BASE],
            'plugin only' => [['pluginName' => 'plug', 'pluginVersion' => '2.0'], 'plug/2.0 ' . self::BASE],
            'plugin version only' => [['pluginVersion' => '2.0'], self::BASE],
            'cms only' => [
                ['cmsName' => 'WordPress', 'cmsVersion' => '6.5.3'],
                'PHP/8.2.10 WordPress/6.5.3 Try (php;version=14.9.0)',
            ],
            'cms version only' => [['cmsVersion' => '6.5.3'], self::BASE],
            'integration type only' => [
                ['integrationType' => 'Onsite'],
                'PHP/8.2.10 Onsite Try (php;version=14.9.0)',
            ],
            'platform and cms without versions' => [
                ['platformName' => 'P', 'cmsName' => 'C'],
                'P PHP/8.2.10 C Try (php;version=14.9.0)',
            ],
        ];
    }

    public function testHostWithoutPlatformFollowsRuntime(): void
    {
        $this->assertSame(
            'PHP/8.2.10 (shop.example.com) Try (php;version=14.9.0)',
            $this->format(self::ua(['storeUrl' => 'https://shop.example.com']))
        );
        $this->assertSame(
            'gp/1.0 PHP/8.2.10 (shop.example.com) Try (php;version=14.9.0)',
            $this->format(self::ua(['storeUrl' => 'shop.example.com', 'pluginName' => 'gp', 'pluginVersion' => '1.0']))
        );
    }

    public function testHostWithPlatformFollowsPlatform(): void
    {
        $this->assertSame(
            'Shop/1 (shop.example.com) PHP/8.2.10 Try (php;version=14.9.0)',
            $this->format(self::ua([
                'platformName' => 'Shop', 'platformVersion' => '1', 'storeUrl' => 'shop.example.com',
            ]))
        );
    }

    /**
     * @dataProvider hostProvider
     */
    #[DataProvider('hostProvider')]
    public function testStoreHostExtraction(string $input, string $expected): void
    {
        $this->assertSame($expected, WpAccessUserAgentFormatter::storeHost($input));
    }

    public static function hostProvider(): array
    {
        return [
            'full url' => ['https://User:Pw@Shop.Example.COM.:8443/p?q=1#f', 'shop.example.com'],
            'bare host' => ['shop.example.com', 'shop.example.com'],
            'host with port and path' => ['shop.example.com:8080/x', 'shop.example.com'],
            'scheme relative' => ['//shop.example.com', 'shop.example.com'],
            'surrounding spaces' => ['  https://shop.example.com/  ', 'shop.example.com'],
            'idn' => ['https://bücher.example/', 'xn--bcher-kva.example'],
            'ipv4' => ['192.0.2.10', '192.0.2.10'],
            'ipv4 url' => ['http://192.0.2.10:8080/shop', '192.0.2.10'],
        ];
    }

    public function testFullUrlNeverLeaksOtherParts(): void
    {
        $header = $this->format(self::ua([
            'platformName' => 'P', 'storeUrl' => 'https://User:Pw@Shop.Example.COM.:8443/p?q=1#f',
        ]));
        $this->assertSame('P (shop.example.com) PHP/8.2.10 Try (php;version=14.9.0)', $header);
        foreach (['User', 'Pw', '8443', '/p', 'q=1', '#f', 'https'] as $part) {
            $this->assertStringNotContainsString($part, $header);
        }
    }

    /**
     * @dataProvider omittedHostProvider
     */
    #[DataProvider('omittedHostProvider')]
    public function testInvalidHostsAreOmitted(?string $input): void
    {
        $this->assertNull(WpAccessUserAgentFormatter::storeHost($input));
        $header = $this->format(self::ua(['platformName' => 'P', 'storeUrl' => $input]));
        $this->assertSame('P ' . self::BASE, $header);
        $this->assertWellFormed($header);
    }

    public static function omittedHostProvider(): array
    {
        return [
            'ipv6' => ['[2001:db8::1]'],
            'ipv6 url' => ['https://[::1]/'],
            'empty' => [''],
            'spaces' => ['   '],
            'scheme only' => ['https://'],
            'underscore' => ['my_shop.example'],
            'numeric not ipv4' => ['999.1.1.1'],
            'spaces inside' => ['not a host'],
            'mailto' => ['mailto:x'],
            'control character' => ["shop\r\n.example.com"],
            'null' => [null],
        ];
    }

    /**
     * @dataProvider cleaningProvider
     */
    #[DataProvider('cleaningProvider')]
    public function testValuesAreCleaned(string $name, ?string $expectedSegment): void
    {
        $header = $this->format(self::ua(['platformName' => $name]));
        $this->assertSame($expectedSegment === null ? self::BASE : $expectedSegment . ' ' . self::BASE, $header);
        $this->assertWellFormed($header);
    }

    public static function cleaningProvider(): array
    {
        return [
            'spaces and slash' => ['Pre sta/Shop', 'Pre-sta-Shop'],
            'non ascii' => ['Café', 'Caf'],
            'symbol only' => ['©', null],
            'parenthesis only' => ['(', null],
            'surrounding spaces' => ['  Shop  ', 'Shop'],
            'run of invalid characters' => ['a () ; b', 'a-b'],
            'control characters' => ["a\r\nX-Injected: y\0\t\x7F", 'a-X-Injected-y'],
            'token characters kept' => ["a!#$%&'*+-.^_`|~9", "a!#$%&'*+-.^_`|~9"],
        ];
    }

    public function testControlCharactersInEveryFieldAreNeutralizedWithoutThrowing(): void
    {
        $ua = self::ua([
            'platformName' => "P\r\n", 'platformVersion' => "1\0", 'storeUrl' => "shop.example.com\n",
            'pluginName' => "\tplug", 'pluginVersion' => "2\x7F", 'cmsName' => "C\x1F", 'cmsVersion' => "3\r",
            'integrationType' => "Off\nsite",
        ]);
        $header = $this->format($ua);
        $this->assertSame(
            'P/1 (shop.example.com) plug/2 PHP/8.2.10 C/3 Off-site Try (php;version=14.9.0)',
            $header
        );
        $this->assertWellFormed($header);
    }

    public function testLongProductIsTruncatedTo64WithoutTrailingSeparators(): void
    {
        $header = $this->format(self::ua(['platformName' => str_repeat('a', 200), 'platformVersion' => '1.0']));
        $segment = explode(' ', $header)[0];
        $this->assertSame(str_repeat('a', 64), $segment);

        $header = $this->format(self::ua(['platformName' => str_repeat('b', 63) . '.-z']));
        $this->assertSame(str_repeat('b', 63) . ' ' . self::BASE, $header);
    }

    public function testPairCutAtSlashKeepsAValidProduct(): void
    {
        $name = str_repeat('n', 63);
        $header = $this->format(self::ua(['pluginName' => $name, 'pluginVersion' => '1.2.3']));
        $this->assertSame($name . ' ' . self::BASE, $header);

        $name = str_repeat('n', 60);
        $header = $this->format(self::ua(['pluginName' => $name, 'pluginVersion' => '1.2.3.4']));
        $this->assertSame($name . '/1.2 ' . self::BASE, $header);
    }

    public function testLongHostStaysInsideParentheses(): void
    {
        $label = str_repeat('h', 63);
        $host = $label . '.' . $label . '.' . $label . '.' . str_repeat('h', 61);
        $this->assertSame(253, strlen($host));
        $header = $this->format(self::ua(['platformName' => 'P', 'storeUrl' => 'https://' . $host . '/']));
        $segment = explode(' ', $header)[1];
        $this->assertLessThanOrEqual(64, strlen($segment));
        $this->assertSame('(' . str_repeat('h', 62) . ')', $segment);
        $this->assertWellFormed($header);
    }

    public function testAllFieldsAtMaximumStayWithin512AndKeepRequiredParts(): void
    {
        $long = str_repeat('x', 300);
        $label = str_repeat('h', 63);
        $ua = self::ua([
            'platformName' => $long, 'platformVersion' => $long,
            'storeUrl' => $label . '.' . $label . '.' . $label . '.' . str_repeat('h', 61),
            'pluginName' => $long, 'pluginVersion' => $long, 'cmsName' => $long, 'cmsVersion' => $long,
            'integrationType' => $long,
        ]);
        $header = $this->format($ua);
        $this->assertLessThanOrEqual(512, strlen($header));
        $this->assertStringContainsString('PHP/8.2.10', $header);
        $this->assertStringContainsString(' Try ', $header);
        $this->assertStringEndsWith('(php;version=14.9.0)', $header);
        foreach (explode(' ', $header) as $segment) {
            $this->assertLessThanOrEqual(64, strlen($segment));
        }
        $this->assertCount(8, explode(' ', $header));
        $this->assertWellFormed($header);
    }

    public function test512CapDropsOptionalSegmentsButKeepsRequiredParts(): void
    {
        $long = str_repeat('x', 300);
        $ua = self::ua(['platformName' => 'Platform', 'pluginName' => 'plugin', 'integrationType' => 'Offsite']);
        $sdk = str_repeat('9', 470);
        $header = $this->format($ua, Environment::PRODUCTION, $sdk);
        $this->assertLessThanOrEqual(512, strlen($header));
        $this->assertSame('Platform PHP/8.2.10 Live (php;version=' . $sdk . ')', $header);

        $header = WpAccessUserAgentFormatter::format($ua, Environment::TEST, $long, str_repeat('9', 300));
        $this->assertStringStartsWith('PHP/' . $long . ' Try ', $header);
        $this->assertStringEndsWith('(php;version=' . str_repeat('9', 300) . ')', $header);
        $this->assertStringNotContainsString('Platform', $header);
    }

    /**
     * @dataProvider controlCharacterProvider
     */
    #[DataProvider('controlCharacterProvider')]
    public function testContainsControlCharacters(string $value, bool $expected): void
    {
        $this->assertSame($expected, WpAccessUserAgentFormatter::containsControlCharacters($value));
    }

    public static function controlCharacterProvider(): array
    {
        return [
            'nul' => ["a\x00", true],
            'tab' => ["a\tb", true],
            'lf' => ["a\nb", true],
            'cr' => ["a\rb", true],
            'unit separator' => ["a\x1F", true],
            'del' => ["a\x7F", true],
            'printable ascii' => ['custom-client/2.0 (x; y)', false],
            'non ascii' => ['Café ©', false],
            'empty' => ['', false],
        ];
    }

    public function testFormattingKeepsNoStateAndDoesNotMutateInput(): void
    {
        $first = self::full();
        $before = clone $first;
        $second = self::ua(['pluginName' => 'other', 'storeUrl' => 'other.example.com']);

        $a = $this->format($first);
        $b = $this->format($second, Environment::PRODUCTION);

        $this->assertEquals($before, $first);
        $this->assertSame('other PHP/8.2.10 (other.example.com) Live (php;version=14.9.0)', $b);
        $this->assertSame($a, $this->format($first));
    }

    public function testValueObjectValidateReportsFieldNamesOnly(): void
    {
        $ua = self::full();
        $this->assertSame([], $ua->validate());
        $ua->pluginName = "plug\r\nX: secret-value";
        $ua->integrationType = "a\tb";
        $errors = $ua->validate();
        $this->assertSame(['pluginName', 'integrationType'], $errors);
        $this->assertStringNotContainsString('secret-value', implode(' ', $errors));
    }
}
