<?php

namespace Tests\Feature\Packages;

use App\Services\Packages\WindowsStoreIconResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The package cards put the icon address straight into an <img>. An image request must get the picture (a redirect to the
 * store image on a Microsoft host), never JSON; scripts still get JSON. Other hosts are never redirected to.
 */
class PackageIconImageTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->actingAs($this->makeUser(['packages.read']));
    }

    private function resolverReturns(?string $url): void
    {
        $this->app->instance(WindowsStoreIconResolver::class, new class($url) extends WindowsStoreIconResolver
        {
            public function __construct(private ?string $url) {}

            public function resolveWindowsStoreIcon(string $name, ?string $slug = null): ?array
            {
                return $this->url === null ? null : ['icon_url' => $this->url, 'product_id' => '9TEST', 'title' => $name];
            }
        });
    }

    public function test_an_image_request_is_sent_on_to_the_store_picture(): void
    {
        $this->resolverReturns('https://store-images.s-microsoft.com/image/apps.1.png');

        $this->get(route('admin.packages.icon.windows-store', ['name' => 'VLC media player']), ['Accept' => 'image/avif,image/webp,*/*'])
            ->assertRedirect('https://store-images.s-microsoft.com/image/apps.1.png');
    }

    public function test_a_script_still_gets_json(): void
    {
        $this->resolverReturns('https://store-images.s-microsoft.com/image/apps.1.png');

        $this->getJson(route('admin.packages.icon.windows-store', ['name' => 'VLC media player']))
            ->assertOk()
            ->assertJson(['icon_url' => 'https://store-images.s-microsoft.com/image/apps.1.png']);
    }

    public function test_an_image_request_is_never_redirected_to_another_host_or_plain_http(): void
    {
        foreach (['https://evil.example/x.png', 'http://store-images.s-microsoft.com/x.png', 'https://microsoft.com.evil.example/x.png'] as $i => $url) {
            Cache::flush();
            $this->resolverReturns($url);
            $this->get(route('admin.packages.icon.windows-store', ['name' => 'App '.$i]), ['Accept' => 'image/*'])->assertNotFound();
        }
    }

    public function test_no_icon_found_gives_not_found_so_the_card_shows_its_fallback(): void
    {
        $this->resolverReturns(null);

        $this->get(route('admin.packages.icon.windows-store', ['name' => 'Course Toolkit']), ['Accept' => 'image/*'])->assertNotFound();
    }
}
