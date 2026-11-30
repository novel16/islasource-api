<?php

namespace Database\Seeders;

use App\Models\Order;
use App\Models\OrderReview;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Rfq;
use App\Models\RfqItem;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class OrderReviewDemoSeeder extends Seeder
{
    /**
     * Seed 10 realistic, idempotent Published buyer reviews for every Published seafood product.
     */
    public function run(): void
    {
        $adminId = User::query()->where('is_admin', true)->value('id')
            ?? User::factory()->admin()->create()->id;

        $buyers = [
            ['name' => 'Maria Santos', 'email' => 'maria.santos@demo.islasource.test', 'location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)'],
            ['name' => 'Carlo Mendoza', 'email' => 'carlo.mendoza@demo.islasource.test', 'location' => 'Mainland Cebu (Jessamae / Island Trucking Hub)'],
            ['name' => 'Liza Villanueva', 'email' => 'liza.villanueva@demo.islasource.test', 'location' => 'Bantayan Island (Santa Fe) — Poblacion'],
            ['name' => 'Mark Tan', 'email' => 'mark.tan@demo.islasource.test', 'location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)'],
            ['name' => 'Grace Pepito', 'email' => 'grace.pepito@demo.islasource.test', 'location' => 'Bantayan Island (Bantayan) — Baod'],
            ['name' => 'Jerome Escario', 'email' => 'jerome.escario@demo.islasource.test', 'location' => 'Mainland Cebu (Jessamae / Island Trucking Hub)'],
            ['name' => 'Rhea Illustrisimo', 'email' => 'rhea.illustrisimo@demo.islasource.test', 'location' => 'Bantayan Island (Madridejos) — Mancilang'],
            ['name' => 'Paolo Ouano', 'email' => 'paolo.ouano@demo.islasource.test', 'location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)'],
            ['name' => 'SheilaAlvarez', 'email' => 'sheila.alvarez@demo.islasource.test', 'location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)'],
            ['name' => 'Dennis Desamparado', 'email' => 'dennis.d@demo.islasource.test', 'location' => 'Bantayan Island (Santa Fe) — Okoy'],
        ];
        $buyers[8]['name'] = 'Sheila Alvarez';

        $products = Product::query()
            ->where('status', 'Published')
            ->with('galleryImages')
            ->orderBy('id')
            ->get();

        foreach ($products as $pIndex => $product) {
            $templates = $this->commentsForProduct($product->name, $product->category);
            $photoPool = array_values(array_filter([
                $product->image,
                ...$product->galleryImages->pluck('image')->all(),
            ]));
            if ($photoPool === []) {
                $photoPool = ['/images/squid.jpg'];
            }

            for ($slot = 0; $slot < 10; $slot++) {
                $slotCode = str_pad((string) ($slot + 1), 2, '0', STR_PAD_LEFT);
                $orderRef = "ORD-DEMO-P{$product->id}-{$slotCode}";
                $photoPath = $photoPool[$slot % count($photoPool)];

                $existingOrder = Order::query()->where('reference', $orderRef)->with('review')->first();
                if ($existingOrder !== null) {
                    if ($existingOrder->review !== null && empty($existingOrder->review->photo_path)) {
                        $existingOrder->review->update(['photo_path' => $photoPath]);
                    }

                    continue;
                }

                $buyer = $buyers[($slot + $pIndex) % count($buyers)];
                $daysAgo = 30 - ($slot * 3) + ($pIndex % 2);
                $completedAt = now()->subDays(max(1, $daysAgo));
                $paidAt = $completedAt->copy()->subHours(18);
                $packedAt = $completedAt->copy()->subHours(8);
                $dispatchedAt = $completedAt->copy()->subHours(5);

                $rfq = Rfq::query()->create([
                    'reference' => "RFQ-DEMO-P{$product->id}-{$slotCode}",
                    'customer_name' => $buyer['name'],
                    'customer_email' => $buyer['email'],
                    'customer_phone' => '+63 917 555 01'.str_pad((string) (($slot + 11) % 99), 2, '0', STR_PAD_LEFT),
                    'delivery_location' => $buyer['location'],
                    'requested_delivery_date' => $completedAt->toDateString(),
                    'customer_notes' => 'Demo verified order for review showcase.',
                    'status' => 'Quoted',
                ]);

                $qty = ($slot % 3) + 3;
                $rfqItem = RfqItem::query()->create([
                    'rfq_id' => $rfq->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_slug' => $product->slug,
                    'unit' => $product->unit,
                    'quantity' => $qty,
                    'customer_notes' => null,
                ]);

                $unitCost = 38_000 + (($pIndex % 4) * 7_000);
                $lineCost = $unitCost * $qty;
                $handling = 15_000;
                $markup = (int) round(($lineCost + $handling) * 0.20);
                $subtotal = $lineCost + $handling + $markup;
                $delivery = str_starts_with($buyer['location'], 'Bantayan Island') ? 0 : 25_000;
                $total = $subtotal + $delivery;
                $quoteToken = Str::random(64);

                $quotation = Quotation::query()->create([
                    'rfq_id' => $rfq->id,
                    'reference' => "QT-DEMO-P{$product->id}-{$slotCode}",
                    'version' => 1,
                    'status' => 'Accepted',
                    'seafood_cost_centavos' => $lineCost,
                    'handling_centavos' => $handling,
                    'markup_percent' => '20.00',
                    'markup_centavos' => $markup,
                    'subtotal_centavos' => $subtotal,
                    'delivery_centavos' => $delivery,
                    'total_centavos' => $total,
                    'deposit_percent' => 100,
                    'deposit_centavos' => $total,
                    'balance_centavos' => 0,
                    'validity_hours' => 48,
                    'valid_until' => $paidAt->copy()->addHours(48),
                    'sent_at' => $paidAt->copy()->subHours(2),
                    'accepted_at' => $paidAt->copy()->subHour(),
                    'confirmed_delivery_date' => $completedAt->toDateString(),
                    'terms' => Quotation::DEFAULT_TERMS,
                    'access_token_hash' => hash('sha256', $quoteToken),
                    'access_token_encrypted' => $quoteToken,
                    'created_by' => $adminId,
                ]);

                $quoteItem = QuotationItem::query()->create([
                    'quotation_id' => $quotation->id,
                    'rfq_item_id' => $rfqItem->id,
                    'product_name' => $product->name,
                    'unit' => $product->unit,
                    'quantity' => $qty,
                    'specs' => 'Packed fresh on Bantayan Island',
                    'is_available' => true,
                    'unit_cost_centavos' => $unitCost,
                    'line_cost_centavos' => $lineCost,
                    'line_selling_centavos' => $subtotal,
                ]);

                $orderToken = Str::random(64);
                $order = Order::query()->create([
                    'quotation_id' => $quotation->id,
                    'rfq_id' => $rfq->id,
                    'reference' => $orderRef,
                    'status' => 'Completed',
                    'payment_status' => 'Paid',
                    'customer_name' => $buyer['name'],
                    'customer_email' => $buyer['email'],
                    'customer_phone' => $rfq->customer_phone,
                    'delivery_location' => $buyer['location'],
                    'requested_delivery_date' => $completedAt->toDateString(),
                    'confirmed_delivery_date' => $completedAt->toDateString(),
                    'subtotal_centavos' => $subtotal,
                    'delivery_centavos' => $delivery,
                    'total_centavos' => $total,
                    'paid_centavos' => $total,
                    'access_token_hash' => hash('sha256', $orderToken),
                    'access_token_encrypted' => $orderToken,
                    'paid_at' => $paidAt,
                    'packed_at' => $packedAt,
                    'dispatched_at' => $dispatchedAt,
                    'dispatch_mode' => str_starts_with($buyer['location'], 'Bantayan Island')
                        ? 'Bantayan Direct Delivery'
                        : (str_contains($buyer['location'], 'Jessamae') ? 'Island Trucking' : 'Ceres Bus Cargo'),
                    'completed_at' => $completedAt,
                ]);

                $itemRating = in_array($slot, [2, 7], true) && ($pIndex % 3 !== 0) ? 4 : 5;
                $serviceRating = $slot === 6 ? 4 : 5;
                $packingRating = $slot === 4 ? 4 : 5;

                $adminReply = match ($slot) {
                    0 => "Maraming salamat po sa pag-order ng {$product->name}! Lagi po kaming kukuha direkta sa mga mangingisda ng Bantayan para sa inyo.",
                    3 => 'Salamat po! Natutuwa kaming dumating nang maayos at sariwa ang styro cargo ninyo.',
                    8 => 'Daghang salamat sa tiwala! Ready po ulit kami sa susunod ninyong seafood request.',
                    default => null,
                };

                $review = OrderReview::factory()->create([
                    'order_id' => $order->id,
                    'status' => 'Published',
                    'service_rating' => $serviceRating,
                    'packing_rating' => $packingRating,
                    'comment' => $templates[$slot],
                    'photo_path' => $photoPath,
                    'masked_author' => OrderReview::maskBuyerIdentity($buyer['name'], $buyer['location']),
                    'admin_reply' => $adminReply,
                    'replied_at' => $adminReply !== null ? $completedAt->copy()->addHours(4) : null,
                    'published_at' => $completedAt->copy()->addHours(2),
                    'created_at' => $completedAt->copy()->addHour(),
                    'updated_at' => $completedAt->copy()->addHours(2),
                ]);

                $review->items()->create([
                    'quotation_item_id' => $quoteItem->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'rating' => $itemRating,
                ]);
            }
        }
    }

    /** @return array<int, string> */
    private function commentsForProduct(string $name, string $category): array
    {
        if ($category === 'Dried seafood') {
            return [
                "Sobrang linis at pantay ang pagkaka-bilad nitong {$name}! Hindi sobrang alat at napakalutong pagka-prito sa almusal.",
                "Tunay na galing Bantayan Island yung {$name}—mabango at bagong hango sa bilaran, malayo sa lumang stocks sa palengke.",
                "Maayos na naka-vacuum/sealed pack yung {$name} pagdating sa Cebu North Bus Terminal, walang amoy sa biyahe.",
                "Nagustuhan ng buong pamilya namin yung {$name}. Mabilis din mag-send ng quotation at waybill update si IslaSource!",
                "Pang-ulam at pang-pasalubong quality itong {$name}. Sakto ang timbang at malalaki ang piraso.",
                "Second order na namin ng {$name} para sa maliit naming kainan sa Cebu—consistent ang lasa at hindi makunat.",
                "Napakadaling kausap sa quote request at kita agad ang Ceres Bus body number kaya na-claim namin agad yung {$name}.",
                "Malinamnam yung {$name} lalo na isawsaw sa sukang may sili! Sulit na sulit ang presyo direkta mula sa isla.",
                "Walang durog at tuyong-tuyo nang maayos ang {$name}. Salamat sa mabilis na pag-source sa Bantayan!",
                "Highly recommended ang {$name} dito sa IslaSource—transparent ang breakdown ng quote at mabilis ang QR Ph checkout.",
            ];
        }

        if ($category === 'Frozen seafood') {
            return [
                "Makapal pa rin ang yelo sa styrofoam pagdating sa terminal! Sobrang tamis at malinis nitong {$name} nang niluto namin sa butter garlic.",
                "Walang lansa at halatang bagong himay bago i-freeze yung {$name}. Ang galing ng pagkaka-seal sa cooler box!",
                "Sakto sa restaurant prep namin itong {$name}—walang halong tubig sa timbang at buo-buo ang laman.",
                "Nakuha namin sa Jessamae hub nang naka-tape nang mahigpit at malamig na malamig pa rin ang {$name}. Solid service!",
                "First time magpa-source online galing Bantayan at hindi kami nabigo sa {$name}. Malambot at manamis-namis!",
                "Kumpleto ang waybill details at picture ng styro bago isakay sa bus. Sobrang sarap ng {$name} pang-baked at sizzling!",
                "Malaking tipid sa oras at legit island quality itong {$name}. Mabilis din sumagot ang admin sa chat.",
                "Panalo ang quality ng {$name}—nagustuhan ng mga bisita namin sa handaan. Oorder ulit kami next month!",
                "Malinis ang pagkaka-pack per pack ng {$name} kaya madaling i-portion sa freezer. Five stars sa pag-iingat sa cargo!",
                "Totoong fresh-frozen mula Bantayan yung {$name}, hindi yung matagal nang naka-stock. Salamat IslaSource!",
            ];
        }

        return [
            "Buhay na buhay ang lasa at amoy-dagat pa talaga yung {$name}! Puno ng yelo ang styrofoam pagka-pickup namin sa Cebu North Bus Terminal.",
            "Diretso mula sa bangka ng Bantayan kaya sobrang tamis ng laman nitong {$name} kahit simpleng sabaw o ihaw lang.",
            "Ang ganda ng klase at malalaki ang nakuha nilang {$name} para sa weekend gathering namin. Sulit bawat kilo!",
            "Mabilis ang coordination sa Ceres bus conductor at saktong ETA dumating yung styro ng {$name}. Walang tapon!",
            "Sobrang sariwa ng {$name}—malayo ang lasa kumpara sa nabibili sa siyudad. Maayos din ang komunikasyon mula quote hanggang pickup.",
            "Dito lang sa Santa Fe ang delivery namin at ang bilis naihatid nang naka-yelo pa rin ang {$name}. Salamat kaayo!",
            "Malinis, mabigat, at punong-puno ang laman ng {$name}. Kita mo talagang bagong hango sa laot bago i-pack.",
            "Nag-send pa sila ng picture ng naka-seal na styro at ticket bago bumiyahe kaya kampante kaming hinintay ang {$name}.",
            "Paborito ng pamilya namin itong {$name} galing Bantayan! Napakadali ng QR Ph payment at malinaw ang official receipt.",
            "10/10 sa freshness ng {$name} at sa pag-handle ng perishable cargo. Siguradong uulit kami sa IslaSource!",
        ];
    }
}
