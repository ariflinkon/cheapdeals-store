<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CheapDealsCatalogTest extends TestCase
{
    /** Facebook campaigns send people to these addresses: they must never change. */
    protected const AD_ADDRESSES = [
        'mayajaal-youtube-course', 'ai-video-making-master-class', 'pc-software-combo-pack', 'preschool-bundle', 'mobile-land-measurement-software-guide',
        'home-cost-calculator', 'visa-processing-course-bangla', 'civil-architectural-mega-combo-package', 'income-tax-return-course-2026-2027',
        'mouza-map-checkout', 'copyright-free-reels-video-bundle', '9000-powerpoint-templates', 'e-gp-tender-dropping', 'idm-lifetime-checkout',
        'excel-shop-management-system',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->artisan('cheapdeals:products')->assertSuccessful();
    }

    public function test_every_ad_address_opens_a_product_with_its_order_form(): void
    {
        foreach (self::AD_ADDRESSES as $slug) {
            $product = Product::query()->where('slug', $slug)->firstOrFail();
            $this->get("/{$slug}/?fbclid=abc&utm_source=facebook")->assertOk()
                ->assertSee(t($product->name, 'bn'))
                ->assertSee(route('checkout.express', $product), false);
            Storage::disk('uploads')->assertExists($product->thumbnail);
        }
    }

    public function test_the_headline_follows_the_ad_that_was_clicked(): void
    {
        $hook = Product::query()->where('slug', 'mobile-land-measurement-software-guide')->firstOrFail()->meta['hooks']['dag'];
        $headline = is_array($hook) ? reset($hook) : $hook;

        $this->get('/mobile-land-measurement-software-guide/')->assertOk()->assertDontSee($headline);
        $this->get('/mobile-land-measurement-software-guide/?h=dag')->assertOk()->assertSee($headline);
        $this->get('/mobile-land-measurement-software-guide/?utm_content=dag')->assertOk()->assertSee($headline);
        $this->get('/mobile-land-measurement-software-guide/?h[]=dag')->assertOk()->assertDontSee($headline);
    }

    public function test_running_the_command_again_keeps_admin_edits_until_refresh_is_asked(): void
    {
        $product = Product::query()->where('slug', 'preschool-bundle')->firstOrFail();
        $product->update(['sale_price' => 99]);

        $this->artisan('cheapdeals:products')->assertSuccessful();
        $this->assertEquals(99, $product->fresh()->sale_price);

        $this->artisan('cheapdeals:products', ['--refresh' => true])->assertSuccessful();
        $this->assertEquals(155, $product->fresh()->sale_price);
        $this->assertSame(count(self::AD_ADDRESSES), Product::query()->count());
    }

    public function test_an_imported_product_moves_to_its_ad_address(): void
    {
        Product::query()->where('slug', 'idm-lifetime-checkout')->firstOrFail()->forceDelete();
        $legacyId = collect((require database_path('data/cheapdeals-catalog.php'))['products'])->firstWhere('slug', 'idm-lifetime-checkout')['legacy_id'];
        $imported = Product::create(['name' => ['en' => 'IDM'], 'slug' => 'idm', 'status' => 'published', 'regular_price' => 199, 'legacy_id' => $legacyId]);

        $this->artisan('cheapdeals:products')->assertSuccessful();
        $this->assertSame('idm-lifetime-checkout', $imported->fresh()->slug);
    }

    public function test_a_long_offer_shows_its_days_in_the_countdown(): void
    {
        $product = Product::query()->where('slug', 'civil-architectural-mega-combo-package')->firstOrFail();
        $product->update(['sale_ends_at' => now()->addDays(5)]);
        $this->get('/'.$product->slug)->assertOk()->assertSee('data-cd="d"', false);

        $product->update(['sale_ends_at' => now()->addHours(5)]);
        $this->get('/'.$product->slug)->assertOk()->assertDontSee('data-cd="d"', false)->assertSee('data-cd="s"', false);
    }
}
