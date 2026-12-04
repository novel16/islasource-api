<?php

namespace App\Services\AI;

use App\Models\BlogPost;
use App\Models\Order;
use App\Models\Product;
use App\Models\Rfq;
use App\Services\PublicCatalogService;
use App\Services\SiteSettingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\RateLimiter;

class AssistantTools
{
    public function __construct(
        private readonly PublicCatalogService $catalog,
        private readonly SiteSettingService $siteSettings,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function declarations(): array
    {
        return [
            [
                'type' => 'function',
                'name' => 'search_seafood_catalog',
                'description' => 'Search currently published Bantayan Island seafood products, minimum order quantities, categories, and verified buyer star ratings.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Optional seafood keyword such as danggit, crab, squid, scallops, dried, fresh, or frozen.',
                        ],
                        'category' => [
                            'type' => 'string',
                            'description' => 'Optional exact category filter: Dried seafood, Fresh seafood, or Frozen seafood.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'get_general_knowledge',
                'description' => 'Look up detailed IslaSource Terms & Policies (refunds, 2-hour terminal inspection, weather delays, privacy) and published Island Blog articles.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'topic' => [
                            'type' => 'string',
                            'description' => 'Optional keyword for the policy or blog topic (e.g. refund, inspection, packing, weather, crabs).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'check_quote_request_status',
                'description' => 'Check the live status of a guest Quote Request (RFQ-...) and whether Admin has acknowledged it. Requires BOTH the RFQ reference number AND the matching customer email address.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'reference' => [
                            'type' => 'string',
                            'description' => 'Quote Request reference such as RFQ-2026-00015.',
                        ],
                        'email' => [
                            'type' => 'string',
                            'description' => 'Customer email address used when submitting the quote request.',
                        ],
                    ],
                    'required' => ['reference', 'email'],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'check_order_status',
                'description' => 'Check the live status, payment status, and Ceres Bus / Island Trucking dispatch waybill details of a guest Order (ORD-...). Requires BOTH the Order reference number AND the matching customer email address.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'reference' => [
                            'type' => 'string',
                            'description' => 'Order reference such as ORD-2026-ABCD12.',
                        ],
                        'email' => [
                            'type' => 'string',
                            'description' => 'Customer email address used on the order.',
                        ],
                    ],
                    'required' => ['reference', 'email'],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(string $name, array $arguments): array
    {
        return match ($name) {
            'search_seafood_catalog' => $this->searchSeafoodCatalog($arguments),
            'get_general_knowledge' => $this->getGeneralKnowledge($arguments),
            'check_quote_request_status' => $this->checkQuoteRequestStatus($arguments),
            'check_order_status' => $this->checkOrderStatus($arguments),
            default => ['error' => "Unknown tool '{$name}'."],
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function searchSeafoodCatalog(array $arguments): array
    {
        $query = trim((string) ($arguments['query'] ?? ''));
        $category = trim((string) ($arguments['category'] ?? ''));
        if (! in_array($category, Product::CATEGORIES, true)) {
            $category = '';
        }

        $paginator = $this->catalog->paginatePublished([
            'search' => $query !== '' ? $query : null,
            'category' => $category !== '' ? $category : null,
            'per_page' => 10,
        ]);

        $items = [];
        foreach ($paginator->items() as $product) {
            $minQty = rtrim(rtrim(number_format((float) $product->min_order_quantity, 3, '.', ''), '0'), '.');
            $ratingAvg = $product->rating_avg !== null ? round((float) $product->rating_avg, 1) : null;

            $items[] = [
                'name' => $product->name,
                'category' => $product->category,
                'min_order' => "{$minQty} {$product->unit}",
                'pricing' => 'Price on request via /request-quote',
                'rating_avg' => $ratingAvg,
                'reviews_count' => (int) ($product->reviews_count ?? 0),
                'availability_note' => $product->availability_note ?: 'Checked with Bantayan suppliers upon quote request.',
                'url' => '/seafood/'.$product->slug,
            ];
        }

        return [
            'count' => count($items),
            'total_matching' => $paginator->total(),
            'catalog_url' => '/seafood',
            'request_quote_url' => '/request-quote',
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function getGeneralKnowledge(array $arguments): array
    {
        $topic = trim((string) ($arguments['topic'] ?? ''));
        $public = $this->siteSettings->publicSettings();

        $blogQuery = BlogPost::query()->publishedLive()->orderByDesc('published_at')->orderByDesc('id');
        if ($topic !== '') {
            $blogQuery->where(function (Builder $builder) use ($topic): void {
                $builder->whereLike('title', '%'.$topic.'%')
                    ->orWhereLike('excerpt', '%'.$topic.'%')
                    ->orWhereLike('body', '%'.$topic.'%')
                    ->orWhereLike('category', '%'.$topic.'%');
            });
        }

        $posts = $blogQuery->limit(5)->get()->map(fn (BlogPost $post): array => [
            'title' => $this->scrubBaseBarangay($post->title),
            'category' => $post->category,
            'summary' => $this->scrubBaseBarangay($post->effectiveExcerpt()),
            'url' => '/blog/'.$post->slug,
        ])->all();

        $termsSections = array_map(function (array $section): array {
            $section['paragraphs'] = array_map(
                fn (string $p): string => $this->scrubBaseBarangay($p),
                is_array($section['paragraphs'] ?? null) ? $section['paragraphs'] : [],
            );
            $section['bullets'] = array_map(
                fn (string $b): string => $this->scrubBaseBarangay($b),
                is_array($section['bullets'] ?? null) ? $section['bullets'] : [],
            );

            return $section;
        }, is_array($public['terms_sections'] ?? null) ? $public['terms_sections'] : []);

        return [
            'business_name' => $public['business_name'],
            'base_location' => 'Bantayan Island',
            'contact_email' => $public['contact_email'],
            'contact_phone' => $public['contact_phone'],
            'terms_url' => '/terms',
            'how_it_works_url' => '/how-it-works',
            'terms_sections' => $termsSections,
            'blog_posts' => $posts,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function checkQuoteRequestStatus(array $arguments): array
    {
        $reference = strtoupper(trim((string) ($arguments['reference'] ?? '')));
        $email = strtolower(trim((string) ($arguments['email'] ?? '')));

        if ($reference === '' || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [
                'found' => false,
                'requires_reference_and_email' => true,
                'message' => 'Both the exact Quote Request reference (RFQ-...) and the matching email address are required.',
            ];
        }

        $failKey = $this->lookupFailKey('rfq', $reference);
        if (RateLimiter::tooManyAttempts($failKey, 5)) {
            return [
                'found' => false,
                'rate_limited' => true,
                'message' => 'Too many unsuccessful lookup attempts for this reference. Please wait a few minutes and double-check your email.',
            ];
        }

        $rfq = Rfq::query()
            ->where('reference', $reference)
            ->whereRaw('LOWER(customer_email) = ?', [$email])
            ->with([
                'items:id,rfq_id,product_name,quantity,unit',
                'quotations' => fn ($query) => $query->orderByDesc('version')->limit(1),
            ])
            ->first();

        if ($rfq === null) {
            RateLimiter::hit($failKey, 300);

            return [
                'found' => false,
                'message' => 'No matching Quote Request was found for that reference and email address.',
            ];
        }

        $acknowledged = in_array($rfq->status, ['Reviewing', 'Waiting', 'Ready', 'Quoted', 'Closed'], true);
        $latestQuote = $rfq->quotations->first();

        $statusMeaning = match ($rfq->status) {
            'New' => 'Received in our queue and waiting for Admin acknowledgement.',
            'Reviewing' => 'Acknowledged by Admin! We are currently checking catch availability and current rates with Bantayan Island suppliers.',
            'Waiting' => 'Acknowledged by Admin. Waiting on supplier catch confirmation or your response to a proposed schedule update.',
            'Ready' => 'Acknowledged by Admin. Supplier availability is confirmed and your official quotation is being finalized.',
            'Quoted' => 'Acknowledged and quoted! Your personal quotation link has been sent to your email.',
            'Closed' => 'This quote request is now closed.',
            default => 'Status: '.$rfq->status,
        };

        $items = $rfq->items->map(function ($item): string {
            $qty = rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.');

            return "{$item->product_name} ({$qty} {$item->unit})";
        })->all();

        $result = [
            'found' => true,
            'reference' => $rfq->reference,
            'status' => $rfq->status,
            'acknowledged_by_admin' => $acknowledged,
            'status_explanation' => $statusMeaning,
            'delivery_location' => $this->publicZoneOnly($rfq->delivery_location),
            'requested_delivery_date' => $rfq->requested_delivery_date?->format('Y-m-d'),
            'items' => $items,
        ];

        if ($rfq->schedule_status !== null) {
            $result['schedule_status'] = $rfq->schedule_status;
            $result['proposed_delivery_date'] = $rfq->proposed_delivery_date?->format('Y-m-d');
            if (filled($rfq->schedule_notice)) {
                $result['schedule_notice'] = $rfq->schedule_notice;
            }
        }

        if ($latestQuote !== null && $latestQuote->status !== 'Draft') {
            $result['latest_quotation'] = [
                'reference' => $latestQuote->reference,
                'status' => $latestQuote->status,
                'valid_until' => $latestQuote->valid_until?->toIso8601String(),
                'confirmed_delivery_date' => $latestQuote->confirmed_delivery_date?->format('Y-m-d'),
                'note' => 'Open the private quotation link sent to your email inbox to review line-item prices, accept, or decline.',
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function checkOrderStatus(array $arguments): array
    {
        $reference = strtoupper(trim((string) ($arguments['reference'] ?? '')));
        $email = strtolower(trim((string) ($arguments['email'] ?? '')));

        if ($reference === '' || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [
                'found' => false,
                'requires_reference_and_email' => true,
                'message' => 'Both the exact Order reference (ORD-...) and the matching email address are required.',
            ];
        }

        $failKey = $this->lookupFailKey('order', $reference);
        if (RateLimiter::tooManyAttempts($failKey, 5)) {
            return [
                'found' => false,
                'rate_limited' => true,
                'message' => 'Too many unsuccessful lookup attempts for this reference. Please wait a few minutes and double-check your email.',
            ];
        }

        $order = Order::query()
            ->where('reference', $reference)
            ->whereRaw('LOWER(customer_email) = ?', [$email])
            ->first();

        if ($order === null) {
            RateLimiter::hit($failKey, 300);

            return [
                'found' => false,
                'message' => 'No matching Order was found for that reference and email address.',
            ];
        }

        $result = [
            'found' => true,
            'reference' => $order->reference,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'delivery_location' => $this->publicZoneOnly($order->delivery_location),
            'requested_delivery_date' => $order->requested_delivery_date?->format('Y-m-d'),
            'confirmed_delivery_date' => $order->confirmed_delivery_date?->format('Y-m-d'),
            'total_php' => 'PHP '.number_format($order->total_centavos / 100, 2),
            'next_step_note' => 'Use the private order link sent to your email inbox to proceed to payment (GCash / Maya), message Admin, or click Confirm Order Received once claimed.',
        ];

        if (in_array($order->status, ['Dispatched', 'Completed'], true)) {
            $result['dispatch'] = [
                'cargo_mode' => $order->dispatch_mode,
                'waybill_or_bus_reference' => $order->dispatch_reference,
                'estimated_arrival' => $order->dispatch_eta,
                'dispatched_at' => $order->dispatched_at?->toIso8601String(),
            ];
        }

        if ($order->status === 'Cancelled' && filled($order->cancel_reason)) {
            $result['cancel_reason'] = $order->cancel_reason;
        }

        if ($order->status === 'Refunded' && filled($order->refund_reason)) {
            $result['refund_reason'] = $order->refund_reason;
        }

        return $result;
    }

    private function lookupFailKey(string $kind, string $reference): string
    {
        $ip = request()?->ip() ?? 'cli';

        return 'assistant_lookup_fail:'.hash('sha256', "{$kind}|{$ip}|{$reference}");
    }

    private function publicZoneOnly(?string $location): ?string
    {
        if ($location === null) {
            return null;
        }

        $trimmed = trim($location);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/\A(Bantayan Island|Mainland Cebu)\s*\([^()]+\)/iu', $trimmed, $matches) === 1) {
            return $this->scrubBaseBarangay($matches[0]);
        }

        $lower = strtolower($trimmed);
        if (str_contains($lower, 'bantayan') || str_contains($lower, 'santa fe') || str_contains($lower, 'madridejos')) {
            return 'Bantayan Island';
        }

        if (str_contains($lower, 'cebu')) {
            return 'Mainland Cebu';
        }

        return 'Service Area';
    }

    private function scrubBaseBarangay(string $text): string
    {
        $sanitized = (string) preg_replace(
            '/\bBaod,\s*Bantayan(?:,\s*Cebu(?:,\s*Philippines)?)?\b/iu',
            'Bantayan Island',
            $text,
        );

        return (string) preg_replace('/\bBaod\b/iu', 'Bantayan Island', $sanitized);
    }
}
