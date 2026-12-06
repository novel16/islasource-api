<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('seo:optimize-products {--dry-run : Preview SEO updates without modifying the database}')]
#[Description('Optimize product SEO metadata with Cebu and Bantayan Island search terms while preserving existing slugs')]
class OptimizeProductSeoCommand extends Command
{
    /**
     * @var array<string, array{meta_title: string, meta_description: string, og_title: string, og_description: string}>
     */
    public const array OPTIMIZATIONS = [
        'danggit-buwad' => [
            'meta_title' => 'Bantayan Danggit Buwad Supplier Cebu (Sun-Dried)',
            'meta_description' => 'Authentic sun-dried Bantayan danggit buwad sourced direct from island producers for Cebu homes & resellers. Free quote; ships via trucking or bus (5 kg+).',
            'og_title' => 'Bantayan Danggit Buwad Supplier Cebu (Sun-Dried)',
            'og_description' => 'Direct-from-island sun-dried Bantayan danggit buwad for Cebu homes, pasalubong, and wholesale resellers. Request a supplier-confirmed quote.',
        ],
        'dried-pusit' => [
            'meta_title' => 'Bantayan Dried Pusit (Buwad Nukos) Supplier Cebu',
            'meta_description' => 'Sun-dried Bantayan dried pusit (buwad nukos / squid) sourced direct from island dryers for Cebu homes & wholesale resellers. Request a free quote today.',
            'og_title' => 'Bantayan Dried Pusit (Buwad Nukos) Supplier Cebu',
            'og_description' => 'Authentic sun-dried Bantayan pusit (buwad nukos) sourced directly from island producers for Bantayan and Mainland Cebu delivery.',
        ],
        'gahot-dried-fish' => [
            'meta_title' => 'Bantayan Gahot Dried Fish (Buwad) — Cebu Delivery',
            'meta_description' => 'Traditional Bantayan Island gahot dried fish (buwad) sourced direct from local producers. Request a quote for Bantayan delivery (3 kg+) or Cebu (5 kg+).',
            'og_title' => 'Bantayan Gahot Dried Fish (Buwad) — Cebu Delivery',
            'og_description' => 'Sun-dried Bantayan Island gahot buwad sourced to order from island dryers. Ships to Cebu via Jessamae trucking or Ceres Bus.',
        ],
        'alimasag-blue-crabs' => [
            'meta_title' => 'Fresh Alimasag (Lambay / Blue Crabs) Bantayan Cebu',
            'meta_description' => 'Fresh Bantayan Island alimasag (lambay / blue swimmer crabs) sourced direct from morning boats. Iced Ceres Bus delivery to Cebu North Bus (5 kg+ min).',
            'og_title' => 'Fresh Alimasag (Lambay / Blue Crabs) Bantayan Cebu',
            'og_description' => 'Sweet, meaty Bantayan Island alimasag (lambay) sourced direct from morning boats and packed on ice for Bantayan and Cebu delivery.',
        ],
        'takab-scallops' => [
            'meta_title' => 'Fresh Takab Scallops Bantayan (Baked Scallops Cebu)',
            'meta_description' => 'Fresh Bantayan takab (takab-takab) half-shell scallops for Cebu baked scallops, restaurants & homes. Sourced on request; iced Ceres Bus dispatch (5 kg+).',
            'og_title' => 'Fresh Takab Scallops Bantayan (Baked Scallops Cebu)',
            'og_description' => 'Fresh Bantayan takab scallops ideal for Cebu baked scallops, grilling, and kitchen prep. Sourced to order and packed on ice.',
        ],
        'scallops-meat' => [
            'meta_title' => 'Frozen Bantayan Scallops Meat Supplier Cebu',
            'meta_description' => 'Clean, shucked frozen Bantayan scallop meat for Cebu homes, baked scallops & restaurant kitchens. Direct supplier quote; iced Ceres Bus transit (5 kg+).',
            'og_title' => 'Frozen Bantayan Scallops Meat Supplier Cebu',
            'og_description' => 'Clean, shucked Bantayan Island frozen scallop meat for Cebu kitchens, baked scallops trays, and wholesale resellers. Request a quote.',
        ],
        'wasay-wasay-shell' => [
            'meta_title' => 'Fresh Wasay-Wasay Shell (Hammer Oyster) Bantayan Cebu',
            'meta_description' => 'Authentic fresh Bantayan Island wasay-wasay shell (hammer oyster) sourced direct from island gatherers. Request a quote for Bantayan or Cebu North Bus.',
            'og_title' => 'Fresh Wasay-Wasay Shell (Hammer Oyster) Bantayan Cebu',
            'og_description' => 'Rare native Bantayan Island wasay-wasay shell (hammer oyster) sourced direct on request and packed cold for Bantayan or Cebu pickup.',
        ],
        'binga-shell' => [
            'meta_title' => 'Fresh Binga Shell (Sea Snail) from Bantayan, Cebu',
            'meta_description' => 'Fresh Bantayan Island binga shell (local sea snail / shellfish) sourced to order from island partners. Free Bantayan drop (3 kg+) or Cebu pickup (5 kg+).',
            'og_title' => 'Fresh Binga Shell (Sea Snail) from Bantayan, Cebu',
            'og_description' => 'Fresh native Bantayan binga shell sourced to order from local gatherers and packed on ice for Bantayan Island or Mainland Cebu.',
        ],
        'baliad-shell' => [
            'meta_title' => 'Fresh Baliad (Bali-ad) Shell from Bantayan, Cebu',
            'meta_description' => 'Fresh Bantayan Island baliad (bali-ad) native shells sourced on request from local fishermen. Packed on ice for Bantayan (3 kg+) or Cebu North Bus (5 kg+).',
            'og_title' => 'Fresh Baliad (Bali-ad) Shell from Bantayan, Cebu',
            'og_description' => 'Authentic Bantayan Island baliad (bali-ad) shellfish sourced directly from island partners and iced for Bantayan or Cebu transit.',
        ],
        'bunsod-shell' => [
            'meta_title' => 'Fresh Bunsod Shell Direct from Bantayan Island, Cebu',
            'meta_description' => 'Fresh native bunsod shell sourced direct from Bantayan Island, Cebu gatherers. Ideal for tinola or grilling—request today’s supplier-confirmed quote.',
            'og_title' => 'Fresh Bunsod Shell Direct from Bantayan Island, Cebu',
            'og_description' => 'Fresh native Bantayan Island bunsod shells sourced to order for Cebu kitchens and home cooks. Request a free quote today.',
        ],
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $updated = 0;
        $unchanged = 0;
        $missing = 0;

        $products = Product::query()
            ->whereIn('slug', array_keys(self::OPTIMIZATIONS))
            ->get()
            ->keyBy('slug');

        foreach (self::OPTIMIZATIONS as $slug => $seo) {
            $product = $products->get($slug);
            if (! $product instanceof Product) {
                $missing++;
                $this->components->twoColumnDetail($slug, '<fg=yellow>skipped (not found)</>');

                continue;
            }

            $dirty = $product->meta_title !== $seo['meta_title']
                || $product->meta_description !== $seo['meta_description']
                || $product->og_title !== $seo['og_title']
                || $product->og_description !== $seo['og_description'];

            if (! $dirty) {
                $unchanged++;
                $this->components->twoColumnDetail($slug, '<fg=gray>already optimized</>');

                continue;
            }

            if ($dryRun) {
                $updated++;
                $this->components->twoColumnDetail(
                    $slug,
                    "<fg=cyan>would update</> → {$seo['meta_title']}"
                );

                continue;
            }

            $product->fill($seo);
            $product->save();
            $updated++;
            $this->components->twoColumnDetail($slug, "<fg=green>updated</> → {$seo['meta_title']}");
        }

        $summary = $dryRun
            ? "Dry run complete: {$updated} would update, {$unchanged} already optimized, {$missing} missing."
            : "SEO optimization complete: {$updated} updated, {$unchanged} already optimized, {$missing} missing.";
        $this->components->info($summary);

        return self::SUCCESS;
    }
}
