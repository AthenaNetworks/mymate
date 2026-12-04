<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Inter-map portals on the map page: MYMATE_MAP_PORTALS_DEFAULT sets whether maps open with them,
 * MYMATE_MAP_PORTALS_TOGGLE whether users get the toolbar's show/hide control. The SPA learns both
 * from meta tags the blade shell emits only when they differ from the defaults.
 */
class MapPortalsSettingTest extends TestCase
{
    use RefreshDatabase;

    /** Evaluate config/mymate.php's `map` section with the given environment variables set. */
    private function mapConfigWith(array $env): array
    {
        foreach ($env as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        try {
            return (require config_path('mymate.php'))['map'];
        } finally {
            foreach (array_keys($env) as $k) {
                unset($_ENV[$k], $_SERVER[$k]);
            }
        }
    }

    public function test_portals_are_shown_and_toggleable_by_default(): void
    {
        $map = $this->mapConfigWith([]);

        $this->assertSame('shown', $map['portals_default']);
        $this->assertTrue($map['portals_toggle']);
    }

    #[DataProvider('defaults')]
    public function test_the_default_reads_hidden_or_false_as_hidden(string $value, string $expected): void
    {
        $this->assertSame($expected, $this->mapConfigWith(['MYMATE_MAP_PORTALS_DEFAULT' => $value])['portals_default']);
    }

    public static function defaults(): array
    {
        return [
            'hidden' => ['hidden', 'hidden'],
            'Hidden, padded' => [' Hidden ', 'hidden'],
            'false' => ['false', 'hidden'],
            'FALSE' => ['FALSE', 'hidden'],
            'shown' => ['shown', 'shown'],
            'true' => ['true', 'shown'],
            'junk' => ['nope', 'shown'],
            'empty' => ['', 'shown'],
        ];
    }

    #[DataProvider('toggles')]
    public function test_the_toggle_is_only_turned_off_by_a_false_value(string $value, bool $expected): void
    {
        $this->assertSame($expected, $this->mapConfigWith(['MYMATE_MAP_PORTALS_TOGGLE' => $value])['portals_toggle']);
    }

    public static function toggles(): array
    {
        return [
            'false' => ['false', false],
            '0' => ['0', false],
            'no' => ['no', false],
            'Off' => ['Off', false],
            'true' => ['true', true],
            '1' => ['1', true],
            'empty' => ['', true],
            'junk' => ['maybe', true],
        ];
    }

    public function test_a_stock_install_emits_no_portal_meta_tags(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk()
            ->assertDontSee('mymate:map-portals', false);
    }

    public function test_the_page_hands_a_hidden_default_and_a_disabled_toggle_to_the_spa(): void
    {
        $this->withoutVite();

        config(['mymate.map.portals_default' => 'hidden']);
        $this->get('/')->assertOk()
            ->assertSee('<meta name="mymate:map-portals" content="hidden">', false)
            ->assertDontSee('mymate:map-portals-toggle', false);

        config(['mymate.map.portals_default' => 'shown', 'mymate.map.portals_toggle' => false]);
        $this->get('/')->assertOk()
            ->assertSee('<meta name="mymate:map-portals-toggle" content="0">', false)
            ->assertDontSee('<meta name="mymate:map-portals" ', false);
    }
}
