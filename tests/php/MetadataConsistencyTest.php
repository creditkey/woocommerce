<?php

declare(strict_types=1);

namespace CreditKeyTests;

use CreditKey\Main;
use WP_UnitTestCase;

final class MetadataConsistencyTest extends WP_UnitTestCase
{
    private function header(): array
    {
        return get_file_data(dirname(__DIR__, 2) . '/credit-key.php', [
            'version' => 'Version',
            'woocommerce' => 'WC tested up to',
            'domain' => 'Text Domain',
        ]);
    }

    private function readme(): string
    {
        return file_get_contents(dirname(__DIR__, 2) . '/readme.txt');
    }

    public function test_versions_agree(): void
    {
        $version = $this->header()['version'];
        self::assertNotSame('', $version);
        self::assertSame($version, Main::VERSION);
        $escaped = preg_quote($version, '/');
        self::assertMatchesRegularExpression('/^Stable tag:\s*' . $escaped . '\h*$/m', $this->readme());
        $changelog = explode('== Changelog ==', $this->readme(), 2);
        self::assertCount(2, $changelog);
        self::assertMatchesRegularExpression('/^= ' . $escaped . ' =\h*$/m', $changelog[1]);
    }

    public function test_declared_tested_versions_match_matrix(): void
    {
        $matrix = json_decode(file_get_contents(dirname(__DIR__) . '/matrix.json'), true, 512, JSON_THROW_ON_ERROR);
        $versions = $matrix['declared_tested_versions'];
        self::assertSame($versions['woocommerce'], $this->header()['woocommerce']);
        self::assertMatchesRegularExpression('/^Tested up to:\s*' . preg_quote($versions['wordpress'], '/') . '\h*$/m', $this->readme());
    }

    public function test_text_domain_header(): void
    {
        self::assertSame('credit-key-payment-gateway', $this->header()['domain']);
    }
}
