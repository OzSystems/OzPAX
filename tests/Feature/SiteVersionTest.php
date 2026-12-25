<?php

namespace Tests\Feature;

use App\Support\SiteVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteVersionTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['/', '/credits', '/stats', '/flights/live', '/flights/heatmap'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.version.token' => 'version_key']);
    }

    public function test_only_the_token_can_set_the_version(): void
    {
        $this->postJson('/api/v1/version', ['title' => 'V9.9.9'])->assertUnauthorized();
        $this->withToken('wrong')->postJson('/api/v1/version', ['title' => 'V9.9.9'])->assertUnauthorized();
        config(['services.version.token' => null]);
        $this->withToken('version_key')->postJson('/api/v1/version', ['title' => 'V9.9.9'])->assertNotFound();

        $this->assertNull(SiteVersion::current());
    }

    public function test_the_title_sets_the_version_in_the_footers_and_on_the_maps(): void
    {
        $this->withToken('version_key')->postJson('/api/v1/version', ['title' => 'OzPax Updates - V0.2.0'])
            ->assertOk()->assertExactJson(['version' => '0.2.0']);

        foreach (self::PAGES as $url) {
            $this->get($url)->assertOk()->assertSee('v0.2.0', false);
        }
    }

    public function test_a_title_without_a_version_keeps_the_last_one(): void
    {
        SiteVersion::setFromTitle('V0.10.1 - Part 2');
        $this->withToken('version_key')->postJson('/api/v1/version', ['title' => 'Support 2.5 hour flights'])
            ->assertOk()->assertExactJson(['version' => null]);

        $this->assertSame('0.10.1', SiteVersion::current());
    }

    public function test_pages_open_before_there_is_a_version(): void
    {
        foreach (self::PAGES as $url) {
            $this->get($url)->assertOk();
        }
    }
}
