<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Content\PageController;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\ProductDailyStat;
use App\Services\Checkout\CartLine;
use App\Services\Checkout\CouponValidator;
use App\Services\Reviews\ReviewService;
use App\Services\Tracking\Identity;
use App\Services\Tracking\PageScripts;
use App\Services\Tracking\Tracker;
use App\Support\Blocks\BlockResolver;
use App\Support\RecentOrders;
use App\Support\Storefront;
use App\Support\Thumbnails;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** The product sales page: review-style layout with an inline checkout. */
class ProductController extends Controller
{
    public function show(Request $request, Tracker $tracker, string $slug): Response|View
    {
        $product = Product::query()->where('slug', $slug)
            ->with(['categories', 'tags', 'activeFiles', 'bundleProducts', 'variants'])
            ->first();

        // Hidden products stay reachable by direct link (landing pages, ads); drafts and private ones do not,
        // except for staff previewing them.
        if (! $product) {
            $request->attributes->set('page_kind', 'page');

            return app()->call([app(PageController::class), 'show']); // a static page, or 404
        }
        abort_unless($product->isLive() || $product->acceptsWaitlist() || auth('admin')->check(), 404);

        app(PageScripts::class)->use($product->tracking);
        $tracker->track('ViewContent', Tracker::productData($product), identity: Identity::fromRequest($request));
        ProductDailyStat::view($product); // admin analytics; written after the response, bots and staff skipped

        // Order bumps and "bought together" are ticked inside the order form (simple products only).
        $simple = fn ($query) => $query->live()->whereDoesntHave('variants', fn ($v) => $v->where('is_active', true));
        $bumps = $product->relatedProducts('order_bump')->tap($simple)->get();
        $together = $product->relatedProducts('frequently_bought')->tap($simple)->whereNotIn('products.id', $bumps->pluck('id'))->limit(4)->get();

        // Automatic offer on this product alone; the order form asks again when the tier or the extras change.
        $tier = $product->defaultVariant();
        $line = new CartLine($product, 1, $tier ? $tier->price() : $product->price(), 'product', $tier);
        $offer = app(CouponValidator::class)->resolve(null, collect([$line]), auth('web')->user()?->email, auth('web')->id());

        $gallery = collect($product->gallery ?? [])->filter()->map(fn ($path) => [
            'full' => Thumbnails::url($path, 1200), 'thumb' => Thumbnails::url($path, 240),
        ])->filter(fn ($img) => $img['full'])->values();

        // Reviews and answered questions: the first few are rendered with the page, the rest load as JSON.
        $reviewService = app(ReviewService::class);
        $showReviews = feature('reviews') && $product->allow_reviews;
        $reviews = $showReviews
            ? $product->reviews()->approved()->with('user:id,name')->latest()->orderByDesc('id')->limit(5)->get()
            : collect();
        $questions = feature('product_qa')
            ? $product->questions()->published()->whereNotNull('answer')->with('user:id,name')->latest('answered_at')->limit(5)->get()
            : collect();

        // Recently viewed products (session only, newest first).
        $recentIds = collect($request->session()->get('recently_viewed', []))->reject(fn ($id) => $id === $product->id)->values();
        $request->session()->put('recently_viewed', collect([$product->id])->merge($recentIds)->take(9)->all());

        return view('shop.product', [
            'product' => $product,
            'image' => Storefront::image($product, 720),
            'gallery' => $gallery,
            'bumps' => $bumps,
            'together' => $together,
            'offerDiscount' => $offer['discount'],
            'hasOffers' => Coupon::query()->where('auto_apply', true)->where('is_active', true)->exists(),
            'description' => $this->description($product),
            'blocks' => filled($product->blocks) ? app(BlockResolver::class)->resolve($product->blocks, $product) : [],
            'showReviews' => $showReviews,
            'reviews' => $reviews,
            'distribution' => $showReviews ? $reviewService->distribution($product) : [],
            'reviewBlock' => $showReviews ? $reviewService->blockReason(auth('web')->user(), $product) : 'closed',
            'questions' => $questions,
            // Social proof beside the order form, as on the checkout page (same switch, cached for a minute).
            'recentOrders' => setting('checkout.recent_orders', true) ? RecentOrders::latest() : [],
            'video' => Storefront::embedUrl($product->demo_video_url),
            'checkoutToken' => Str::random(40),
            'user' => auth('web')->user(),
        ]);
    }

    /** Sanitised description HTML (imported WooCommerce content keeps its formatting, not its scripts). */
    protected function description(Product $product): string
    {
        if (! empty(((array) $product->meta)['description_is_html'])) {
            return $product->descriptionHtml(); // staff-written HTML, scripts already removed by the model
        }
        $html = t($product->description);
        if ($html === '') {
            return '';
        }
        // ChatGPT exports carry data-start/data-end attributes on every tag.
        $html = preg_replace('/\sdata-(start|end)="\d+"/', '', $html);

        return (string) str($html)->sanitizeHtml();
    }
}
