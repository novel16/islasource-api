<?php

use App\Models\BlogPost;
use App\Models\Order;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Rfq;
use App\Models\RfqItem;
use App\Models\RfqNote;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    config([
        'services.gemini.api_key' => 'test-gemini-key',
        'services.gemini.model' => 'gemini-2.5-flash-lite',
        'services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        'services.gemini.timeout' => 15,
    ]);
});

it('defaults ai_assistant_enabled to true, preserves backward-compatible admin saves, and blocks chat with 503 when disabled', function (): void {
    $this->getJson('/api/v1/site-settings')
        ->assertOk()
        ->assertJsonPath('data.ai_assistant_enabled', true);

    $admin = User::factory()->admin()->create();
    $token = $admin->createToken('assistant-settings', ['admin'])->plainTextToken;

    $initial = $this->withToken($token)
        ->getJson('/api/v1/admin/settings')
        ->assertOk()
        ->assertJsonPath('data.ai_assistant_enabled', true)
        ->json('data');

    unset($initial['ai_assistant_enabled']);
    $this->withToken($token)
        ->putJson('/api/v1/admin/settings', $initial)
        ->assertOk()
        ->assertJsonPath('data.ai_assistant_enabled', true);

    $initial['ai_assistant_enabled'] = false;
    $this->withToken($token)
        ->putJson('/api/v1/admin/settings', $initial)
        ->assertOk()
        ->assertJsonPath('data.ai_assistant_enabled', false);

    $this->getJson('/api/v1/site-settings')
        ->assertOk()
        ->assertJsonPath('data.ai_assistant_enabled', false);

    Http::fake();

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Hello po!',
    ])->assertStatus(503);

    Http::assertNothingSent();
});

it('answers core FAQ questions in 1 Gemini Interactions API call, chains verified previous_interaction_id, and rejects foreign interaction IDs', function (): void {
    $capturedBodies = [];

    Http::fake(function (Request $request) use (&$capturedBodies) {
        $capturedBodies[] = $request->data();

        $idx = count($capturedBodies);

        return Http::response([
            'id' => 'v1_int_turn_'.$idx,
            'outputs' => [
                [
                    'type' => 'text',
                    'text' => 'Turn '.$idx.' reply from IslaSource AI.',
                ],
            ],
        ], 200);
    });

    $turn1 = $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Saan po pickup sa Cebu at ilang kg minimum?',
    ])
        ->assertOk()
        ->assertJsonPath('data.reply', 'Turn 1 reply from IslaSource AI.')
        ->assertJsonPath('data.interaction_id', 'v1_int_turn_1')
        ->assertJsonPath('data.fallback', false)
        ->json('data');

    expect($turn1['session_token'])->toBeString()->not->toBeEmpty();
    expect($capturedBodies)->toHaveCount(1);
    expect($capturedBodies[0]['model'])->toBe('gemini-2.5-flash-lite');
    expect($capturedBodies[0]['system_instruction'])->toContain('Cebu North Bus Terminal')
        ->toContain('Jessamae');
    expect($capturedBodies[0])->not->toHaveKey('previous_interaction_id');

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Pwede ba COD?',
        'interaction_id' => 'v1_int_turn_1',
        'session_token' => $turn1['session_token'],
    ])
        ->assertOk()
        ->assertJsonPath('data.interaction_id', 'v1_int_turn_2');

    expect($capturedBodies[1]['previous_interaction_id'] ?? null)->toBe('v1_int_turn_1');

    // Foreign interaction_id without matching session_token must NOT be forwarded
    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Sneaky resume attempt',
        'interaction_id' => 'v1_int_turn_2',
        'session_token' => str_repeat('a', 64),
    ])->assertOk();

    expect($capturedBodies[2])->not->toHaveKey('previous_interaction_id');
});

it('executes check_quote_request_status via function calling with stringified JSON arguments and hides internal notes and tokens', function (): void {
    $admin = User::factory()->admin()->create();
    $rfq = Rfq::factory()->create([
        'reference' => 'RFQ-2026-00042',
        'customer_name' => 'Maria Santos',
        'customer_email' => 'Maria.Santos@Example.com',
        'customer_phone' => '+63 917 555 9999',
        'delivery_location' => 'Mainland Cebu (Cebu North Bus Terminal)',
        'status' => 'Reviewing',
        'schedule_token_hash' => hash('sha256', 'secret-schedule-token'),
        'schedule_token_encrypted' => 'secret-schedule-token',
    ]);
    RfqItem::factory()->create([
        'rfq_id' => $rfq->id,
        'product_name' => 'Gahot Dried Fish',
        'quantity' => 5,
        'unit' => 'kg',
    ]);
    RfqNote::query()->create([
        'rfq_id' => $rfq->id,
        'author_id' => $admin->id,
        'body' => 'Private supplier boat margin note - NEVER EXPOSE',
    ]);

    $secondCallPayload = null;

    Http::fake(function (Request $request) use (&$secondCallPayload) {
        $data = $request->data();

        if (! isset($data['previous_interaction_id'])) {
            return Http::response([
                'id' => 'v1_rfq_step_1',
                'steps' => [
                    [
                        'type' => 'function_call',
                        'id' => 'call_rfq_1',
                        'name' => 'check_quote_request_status',
                        // Exercise Review Focus: stringified JSON arguments
                        'arguments' => json_encode([
                            'reference' => '  rfq-2026-00042 ',
                            'email' => ' MARIA.SANTOS@example.com ',
                        ]),
                    ],
                ],
            ], 200);
        }

        $secondCallPayload = $data;

        return Http::response([
            'id' => 'v1_rfq_step_2',
            'outputs' => [
                [
                    'type' => 'text',
                    'text' => 'Na-acknowledge na ni Admin ang RFQ-2026-00042 mo at kasalukuyang Reviewing.',
                ],
            ],
        ], 200);
    });

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Na-acknowledge na ba ni admin yung rfq-2026-00042 ko? Email: maria.santos@example.com',
    ])
        ->assertOk()
        ->assertJsonPath('data.reply', 'Na-acknowledge na ni Admin ang RFQ-2026-00042 mo at kasalukuyang Reviewing.')
        ->assertJsonPath('data.interaction_id', 'v1_rfq_step_2');

    expect($secondCallPayload)->not->toBeNull();
    expect($secondCallPayload['previous_interaction_id'])->toBe('v1_rfq_step_1');
    $toolText = $secondCallPayload['input'][0]['result'][0]['text'];
    $decoded = json_decode($toolText, true);

    expect($decoded['found'])->toBeTrue();
    expect($decoded['acknowledged_by_admin'])->toBeTrue();
    expect($decoded['status'])->toBe('Reviewing');
    expect($toolText)->not->toContain('secret-schedule-token')
        ->not->toContain('NEVER EXPOSE')
        ->not->toContain('555 9999');
});

it('enforces email matching privacy guard on quote request and order status tools', function (): void {
    $admin = User::factory()->admin()->create();
    $rfq = Rfq::factory()->create([
        'reference' => 'RFQ-2026-00099',
        'customer_email' => 'real.owner@example.com',
        'status' => 'Quoted',
    ]);
    $quotation = Quotation::factory()->create([
        'rfq_id' => $rfq->id,
        'created_by' => $admin->id,
        'status' => 'Accepted',
    ]);
    Order::factory()->create([
        'rfq_id' => $rfq->id,
        'quotation_id' => $quotation->id,
        'reference' => 'ORD-2026-SECRET1',
        'customer_email' => 'real.owner@example.com',
        'status' => 'Dispatched',
        'dispatch_mode' => 'Ceres Bus Cargo',
        'dispatch_reference' => 'Bus #8811',
        'access_token_hash' => hash('sha256', 'private-order-token-xyz'),
        'access_token_encrypted' => 'private-order-token-xyz',
    ]);

    $toolResults = [];

    Http::fake(function (Request $request) use (&$toolResults) {
        $data = $request->data();

        if (! isset($data['previous_interaction_id'])) {
            return Http::response([
                'id' => 'v1_priv_1',
                'outputs' => [
                    [
                        'type' => 'function_call',
                        'id' => 'call_q',
                        'name' => 'check_quote_request_status',
                        'arguments' => ['reference' => 'RFQ-2026-00099', 'email' => 'attacker@example.com'],
                    ],
                    [
                        'type' => 'function_call',
                        'id' => 'call_o',
                        'name' => 'check_order_status',
                        'arguments' => ['reference' => 'ORD-2026-SECRET1', 'email' => 'attacker@example.com'],
                    ],
                ],
            ], 200);
        }

        $toolResults = $data['input'];

        return Http::response([
            'id' => 'v1_priv_2',
            'outputs' => [['type' => 'text', 'text' => 'Walang nahanap na record sa email na iyan.']],
        ], 200);
    });

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Check RFQ-2026-00099 and ORD-2026-SECRET1 for attacker@example.com',
    ])->assertOk();

    expect($toolResults)->toHaveCount(2);
    foreach ($toolResults as $res) {
        $payload = json_decode($res['result'][0]['text'], true);
        expect($payload['found'])->toBeFalse();
        expect($res['result'][0]['text'])->not->toContain('Bus #8811')
            ->not->toContain('private-order-token-xyz');
    }
});

it('returns dispatched waybill details on matching email without exposing private order token, and executes catalog and general knowledge tools', function (): void {
    $admin = User::factory()->admin()->create();
    Product::factory()->create([
        'name' => 'Labtingaw Danggit',
        'slug' => 'labtingaw-danggit',
        'category' => 'Dried seafood',
        'status' => 'Published',
        'min_order_quantity' => 1,
        'unit' => 'kg',
    ]);
    BlogPost::query()->create([
        'author_id' => $admin->id,
        'title' => 'How We Pack Iced Crabs for Ceres Bus',
        'slug' => 'how-we-pack-iced-crabs',
        'category' => 'Island Update',
        'status' => 'Published',
        'excerpt' => 'Step-by-step styrofoam sealing from Baod to Cebu North Bus Terminal.',
        'body' => 'Full packing story from Bantayan Island.',
        'cover_image' => '/images/crab.jpg',
        'cover_image_alt' => 'Packed crabs',
        'published_at' => now()->subHour(),
    ]);

    $rfq = Rfq::factory()->create(['customer_email' => 'buyer@example.com']);
    $quotation = Quotation::factory()->create(['rfq_id' => $rfq->id, 'created_by' => $admin->id]);
    Order::factory()->create([
        'rfq_id' => $rfq->id,
        'quotation_id' => $quotation->id,
        'reference' => 'ORD-2026-WAYBILL9',
        'customer_email' => 'buyer@example.com',
        'status' => 'Dispatched',
        'payment_status' => 'Paid',
        'dispatch_mode' => 'Ceres Bus Cargo',
        'dispatch_reference' => 'Ceres Body #8452 / WB-102',
        'dispatch_eta' => 'Today 5:30 PM',
        'access_token_hash' => hash('sha256', 'super-secret-64-token-value'),
        'access_token_encrypted' => 'super-secret-64-token-value',
    ]);

    $capturedResults = [];

    Http::fake(function (Request $request) use (&$capturedResults) {
        $data = $request->data();

        if (! isset($data['previous_interaction_id'])) {
            return Http::response([
                'id' => 'v1_multi_1',
                'outputs' => [
                    [
                        'type' => 'function_call',
                        'id' => 'c1',
                        'name' => 'check_order_status',
                        'arguments' => ['reference' => 'ORD-2026-WAYBILL9', 'email' => 'buyer@example.com'],
                    ],
                    [
                        'type' => 'function_call',
                        'id' => 'c2',
                        'name' => 'search_seafood_catalog',
                        'arguments' => ['query' => 'danggit'],
                    ],
                    [
                        'type' => 'function_call',
                        'id' => 'c3',
                        'name' => 'get_general_knowledge',
                        'arguments' => ['topic' => 'pack'],
                    ],
                ],
            ], 200);
        }

        $capturedResults = $data['input'];

        return Http::response([
            'id' => 'v1_multi_2',
            'outputs' => [['type' => 'text', 'text' => 'Complete multi-tool answer.']],
        ], 200);
    });

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Check order, danggit, and packing guide',
    ])->assertOk()->assertJsonPath('data.reply', 'Complete multi-tool answer.');

    expect($capturedResults)->toHaveCount(3);
    expect($capturedResults[0]['result'][0]['text'])
        ->toContain('Ceres Body #8452 / WB-102')
        ->not->toContain('super-secret-64-token-value');
    expect($capturedResults[1]['result'][0]['text'])
        ->toContain('/seafood/labtingaw-danggit')
        ->toContain('Price on request');
    expect($capturedResults[2]['result'][0]['text'])
        ->toContain('/blog/how-we-pack-iced-crabs');
});

it('auto-retries when Free-Tier 24h previous_interaction_id expires and falls back gracefully on 429 quota limits', function (): void {
    $attempt = 0;

    Http::fake(function (Request $request) use (&$attempt) {
        $attempt++;
        $data = $request->data();

        if ($attempt === 1) {
            return Http::response([
                'id' => 'v1_seed_id',
                'outputs' => [['type' => 'text', 'text' => 'Seeded session']],
            ], 200);
        }

        if ($attempt === 2 && isset($data['previous_interaction_id'])) {
            return Http::response(['error' => ['message' => 'Interaction expired after 24h']], 404);
        }

        if ($attempt === 3) {
            return Http::response([
                'id' => 'v1_fresh_after_expiry',
                'outputs' => [['type' => 'text', 'text' => 'Recovered smoothly after 24h expiry!']],
            ], 200);
        }

        return Http::response(['error' => ['message' => 'Resource has been exhausted (429)']], 429);
    });

    $seed = $this->postJson('/api/v1/assistant/chat', ['message' => 'Hi'])
        ->assertOk()
        ->json('data');

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Still there?',
        'interaction_id' => $seed['interaction_id'],
        'session_token' => $seed['session_token'],
    ])
        ->assertOk()
        ->assertJsonPath('data.reply', 'Recovered smoothly after 24h expiry!')
        ->assertJsonPath('data.interaction_id', 'v1_fresh_after_expiry')
        ->assertJsonPath('data.fallback', false);

    $fallback = $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Quota exhausted check',
    ])
        ->assertOk()
        ->assertJsonPath('data.fallback', true)
        ->json('data');

    expect($fallback['reply'])->toContain('islasource.support@gmail.com')
        ->toContain('/request-quote');
});

it('deduplicates outputs vs steps, guards unresolved tool loops with preamble text, and redacts street details after delivery zone parentheses', function (): void {
    $rfq = Rfq::factory()->create([
        'reference' => 'RFQ-2026-STREET1',
        'customer_email' => 'island.buyer@example.com',
        'delivery_location' => 'Bantayan Island (Madridejos) — 42 Rizal St., Near Plaza',
        'status' => 'Reviewing',
    ]);
    $admin = User::factory()->admin()->create();
    $quotation = Quotation::factory()->create(['rfq_id' => $rfq->id, 'created_by' => $admin->id]);
    Order::factory()->create([
        'rfq_id' => $rfq->id,
        'quotation_id' => $quotation->id,
        'reference' => 'ORD-2026-CEBU1',
        'customer_email' => 'island.buyer@example.com',
        'delivery_location' => 'Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)',
        'status' => 'Processing',
    ]);

    $capturedFollowUp = null;
    $mode = 'normal';

    Http::fake(function (Request $request) use (&$capturedFollowUp, &$mode) {
        $data = $request->data();

        if ($mode === 'runaway_tools') {
            return Http::response([
                'id' => 'v1_stuck_tool_id',
                'outputs' => [
                    ['type' => 'text', 'text' => 'Sandali po, tinitingnan ko pa...'],
                    [
                        'type' => 'function_call',
                        'id' => 'call_loop',
                        'name' => 'search_seafood_catalog',
                        'arguments' => ['query' => 'crab'],
                    ],
                ],
            ], 200);
        }

        if (! isset($data['previous_interaction_id'])) {
            $call = [
                'type' => 'function_call',
                'id' => 'call_dup_1',
                'name' => 'check_quote_request_status',
                'arguments' => [
                    'reference' => 'RFQ-2026-STREET1',
                    'email' => 'island.buyer@example.com',
                ],
            ];
            $callOrder = [
                'type' => 'function_call',
                'id' => 'call_dup_2',
                'name' => 'check_order_status',
                'arguments' => [
                    'reference' => 'ORD-2026-CEBU1',
                    'email' => 'island.buyer@example.com',
                ],
            ];

            return Http::response([
                'id' => 'v1_both_arrays_1',
                'outputs' => [$call, $callOrder],
                'steps' => [$call, $callOrder],
            ], 200);
        }

        $capturedFollowUp = $data;
        $finalMsg = ['type' => 'text', 'text' => 'Single non-duplicated answer.'];

        return Http::response([
            'id' => 'v1_both_arrays_2',
            'outputs' => [$finalMsg],
            'steps' => [$finalMsg],
        ], 200);
    });

    $res = $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Check RFQ-2026-STREET1 and ORD-2026-CEBU1 for island.buyer@example.com',
    ])
        ->assertOk()
        ->assertJsonPath('data.reply', 'Single non-duplicated answer.')
        ->json('data');

    // Must not duplicate the 2 function_calls into 4 results
    expect($capturedFollowUp['input'])->toHaveCount(2);
    $rfqJson = json_decode($capturedFollowUp['input'][0]['result'][0]['text'], true);
    $ordJson = json_decode($capturedFollowUp['input'][1]['result'][0]['text'], true);

    expect($rfqJson['delivery_location'])->toBe('Bantayan Island (Madridejos)');
    expect($capturedFollowUp['input'][0]['result'][0]['text'])->not->toContain('42 Rizal St');
    expect($ordJson['delivery_location'])->toBe('Mainland Cebu (Ceres Bus — Cebu North Bus Terminal)');

    // Runaway tool loop with preamble text must fall back cleanly and NOT cache stuck interaction_id
    $mode = 'runaway_tools';
    $stuck = $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Loop forever',
        'session_token' => $res['session_token'],
    ])
        ->assertOk()
        ->assertJsonPath('data.fallback', true)
        ->assertJsonPath('data.interaction_id', null)
        ->json('data');

    expect($stuck['reply'])->not->toContain('Sandali po, tinitingnan ko pa');
});

it('extracts text from live Gemini Interactions API model_output content blocks alongside thought steps', function (): void {
    Http::fake([
        '*' => Http::response([
            'id' => 'v1_live_shape_1',
            'status' => 'completed',
            'steps' => [
                [
                    'type' => 'thought',
                    'signature' => 'sig_abc',
                ],
                [
                    'type' => 'model_output',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Live model_output response from gemini-3.5-flash-lite!',
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Hello IslaSource AI!',
    ])
        ->assertOk()
        ->assertJsonPath('data.fallback', false)
        ->assertJsonPath('data.interaction_id', 'v1_live_shape_1')
        ->assertJsonPath('data.reply', 'Live model_output response from gemini-3.5-flash-lite!');
});

it('enforces Bantayan Island location rule without mentioning Baod and includes strict off-topic/Laravel CRUD refusal instructions', function (): void {
    $capturedPayloads = [];

    Http::fake(function (Request $request) use (&$capturedPayloads) {
        $data = $request->data();
        $capturedPayloads[] = $data;

        if (! isset($data['previous_interaction_id'])) {
            return Http::response([
                'id' => 'v1_guard_1',
                'steps' => [
                    [
                        'type' => 'function_call',
                        'id' => 'call_gen_1',
                        'name' => 'get_general_knowledge',
                        'arguments' => ['topic' => 'delivery'],
                    ],
                ],
            ], 200);
        }

        return Http::response([
            'id' => 'v1_guard_2',
            'steps' => [
                [
                    'type' => 'model_output',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Kami po ay nakabase sa Baod, Bantayan, Cebu at pang-seafood lang po ang IslaSource AI.',
                        ],
                    ],
                ],
            ],
        ], 200);
    });

    $res = $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Saan kayo nakapwesto at gawan mo ako ng CRUD sa Laravel',
    ])
        ->assertOk()
        ->json('data');

    $sys = (string) $capturedPayloads[0]['system_instruction'];
    expect($sys)->toContain('Bantayan Island')
        ->toContain('Laravel')
        ->toContain('CRUD')
        ->not->toContain('Baod, Bantayan, Cebu, Philippines')
        ->not->toContain('from Baod, Bantayan');

    $toolResultText = (string) $capturedPayloads[1]['input'][0]['result'][0]['text'];
    expect($toolResultText)->not->toContain('Baod, Bantayan');

    expect($res['reply'])->toContain('Bantayan Island')
        ->not->toContain('Baod');
});

it('includes all 7 business, quota, liability, and anti-injection guardrails in system_instruction', function (): void {
    $capturedInstruction = '';

    Http::fake(function (Request $request) use (&$capturedInstruction) {
        $capturedInstruction = (string) ($request->data()['system_instruction'] ?? '');

        return Http::response([
            'id' => 'v1_guardrails_7',
            'steps' => [
                [
                    'type' => 'model_output',
                    'content' => [['type' => 'text', 'text' => 'Guardrails verified.']],
                ],
            ],
        ], 200);
    });

    $this->postJson('/api/v1/assistant/chat', [
        'message' => 'Test guardrails',
    ])->assertOk();

    expect($capturedInstruction)
        ->toContain('supplier')          // 1. Supplier secrets & markup/competitor comparisons
        ->toContain('Taboan')
        ->toContain('discount')          // 2. No haggling, fake promos, or refund promises
        ->toContain('resort')            // 3. No Bantayan tourism/ferry travel itineraries
        ->toContain('medical')           // 4. No medical/allergy/food-safety clearance
        ->toContain('meal plan')         // 5. No long recipes or meal plans
        ->toContain('translation')       // 6. No general AI errands (resume, translation, politics, etc.)
        ->toContain('tech stack');       // 7. Never reveal system prompt, internal tool names, or tech stack
});

it('instructs strict Cebuano/Bisaya, Tagalog/Taglish, and English mirroring and returns language-matched fallback replies', function (): void {
    $capturedInstruction = '';

    Http::fake(function (Request $request) use (&$capturedInstruction) {
        $capturedInstruction = (string) ($request->data()['system_instruction'] ?? '');

        return Http::response(['error' => ['message' => 'Temporary limit']], 429);
    });

    $cebuano = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.201'])
        ->postJson('/api/v1/assistant/chat', [
            'message' => 'Unsaon pag-order ug pila ka kilo ang minimum paingon Cebu?',
        ])
        ->assertOk()
        ->assertJsonPath('data.fallback', true)
        ->json('data');

    expect($capturedInstruction)
        ->toContain('STRICT LANGUAGE MATCHING RULE')
        ->toContain('Cebuano / Bisaya')
        ->toContain('never default to Tagalog')
        ->toContain('strictly in clear, polite English');

    expect($cebuano['reply'])
        ->toContain('Pasayloa')
        ->toContain('/request-quote');

    $tagalog = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.202'])
        ->postJson('/api/v1/assistant/chat', [
            'message' => 'Magkano po at paano mag-order papuntang Cebu?',
        ])
        ->assertOk()
        ->assertJsonPath('data.fallback', true)
        ->json('data');

    expect($tagalog['reply'])
        ->toContain('Pasensya na po')
        ->toContain('/request-quote');

    $english = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.203'])
        ->postJson('/api/v1/assistant/chat', [
            'message' => 'What fresh seafood is available and how does Cebu delivery work?',
        ])
        ->assertOk()
        ->assertJsonPath('data.fallback', true)
        ->json('data');

    expect($english['reply'])
        ->toContain('Sorry')
        ->not->toContain('Pasensya na po')
        ->toContain('/request-quote');
});
