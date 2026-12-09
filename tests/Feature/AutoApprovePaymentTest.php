<?php

use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderApprovalService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\MultiServer\Models\Location;
use Modules\MultiServer\Models\Server;
use Modules\TelegramBot\Http\Controllers\WebhookController;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * These helpers are prefixed to avoid colliding with the global Pest helpers
 * declared by the other feature test files.
 */
function aaServer(array $overrides = []): Server
{
    $location = Location::create([
        'name' => 'Germany',
        'slug' => 'germany-'.uniqid(),
        'flag' => '🇩🇪',
        'is_active' => true,
    ]);

    return Server::create(array_merge([
        'location_id' => $location->id,
        'type' => 'xui',
        'name' => 'Auto approve server',
        'ip_address' => '1.2.3.4',
        'port' => 2053,
        'username' => 'admin',
        'password' => 'secret',
        'is_https' => true,
        'path' => '/',
        'inbound_id' => 1,
        'capacity' => 100,
        'current_users' => 0,
        'is_active' => true,
        'link_type' => 'single',
    ], $overrides));
}

function aaPlan(): Plan
{
    return Plan::factory()->create([
        'name' => 'Auto Approve Plan',
        'price' => 120000,
        'volume_gb' => 30,
        'duration_days' => 30,
        'server_type' => 'all',
    ]);
}

function aaUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'telegram_chat_id' => null,
    ], $overrides));
}

function aaSettings(array $overrides = []): void
{
    $base = [
        'panel_type' => 'xui',
        'enable_multilocation' => '1',
        'xui_link_type' => 'single',
        'telegram_bot_token' => 'test-bot-token',
    ];

    foreach (array_merge($base, $overrides) as $key => $value) {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}

function aaOrder(User $user, Plan $plan, Server $server, array $overrides = []): Order
{
    return Order::create(array_merge([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'server_id' => $server->id,
        'status' => 'pending',
        'source' => 'web',
        'amount' => $plan->price,
        'payment_method' => 'card',
        'card_payment_receipt' => 'receipts/receipt.jpg',
    ], $overrides));
}

function aaInboundListResponse(): array
{
    return [
        'success' => true,
        'obj' => [[
            'id' => 1,
            'remark' => 'Inbound',
            'protocol' => 'vless',
            'port' => 443,
            'listen' => '',
            'streamSettings' => json_encode(['network' => 'ws', 'security' => 'tls']),
        ]],
    ];
}

function aaClientsResponse(string $email, array $clients = []): array
{
    if ($clients === []) {
        $clients = [['id' => 'client-uuid', 'email' => $email, 'subId' => 'client-sub']];
    }

    return [
        'success' => true,
        'obj' => [
            'id' => 1,
            'settings' => json_encode(['clients' => $clients]),
        ],
    ];
}

function aaFakeXui(array $overrides = []): void
{
    Http::fake(array_merge([
        'https://1.2.3.4:2053/*login*' => Http::response(['success' => true], 200),
        'https://1.2.3.4:2053/*panel/api/inbounds/list' => Http::response(aaInboundListResponse(), 200),
        'https://1.2.3.4:2053/*panel/api/inbounds/get/*' => Http::response(aaClientsResponse('other-user', []), 200),
        'https://1.2.3.4:2053/*panel/api/inbounds/addClient' => Http::response(['success' => true, 'msg' => 'Client added'], 200),
        'https://1.2.3.4:2053/*panel/api/inbounds/updateClient/*' => Http::response(['success' => true, 'msg' => 'Client updated'], 200),
        'https://1.2.3.4:2053/*resetClientTraffic*' => Http::response(['success' => true], 200),
    ], $overrides));
}

it('keeps card receipts pending while auto approval is disabled', function () {
    aaSettings();
    aaFakeXui();
    Http::fake();

    $order = aaOrder(aaUser(), aaPlan(), aaServer());

    expect(OrderApprovalService::autoApproveEnabled())->toBeFalse()
        ->and(app(OrderApprovalService::class)->approveAutomatically($order))->toBeFalse()
        ->and($order->fresh()->status)->toBe('pending');

    Http::assertNothingSent();
});

it('auto approves a web card receipt and provisions the subscription', function () {
    Storage::fake('public');
    $telegram = fakeTelegram();
    aaSettings([
        'auto_approve_payments' => '1',
        'telegram_admin_chat_id' => '4242',
    ]);
    aaFakeXui();

    $user = aaUser();
    $plan = aaPlan();
    $server = aaServer();
    $order = aaOrder($user, $plan, $server);

    $response = $this->actingAs($user)->post(route('payment.card.submit', $order), [
        'receipt' => UploadedFile::fake()->image('receipt.jpg'),
    ]);

    $response->assertRedirect(route('dashboard'));

    $order->refresh();
    expect($order->status)->toBe('paid')
        ->and($order->panel_username)->not->toBeEmpty()
        ->and($order->config_details)->not->toBeEmpty()
        ->and((int) $server->fresh()->current_users)->toBe(1);

    // The admin still gets the receipt, but with the reject action only.
    $photoMessages = $telegram->payloadsFor('sendPhoto');
    expect($photoMessages)->not->toBeEmpty();

    $markup = $photoMessages[0]['reply_markup'] ?? '';
    $markup = is_string($markup) ? $markup : json_encode($markup);
    expect($markup)->toContain('admin_reject_'.$order->id)
        ->not->toContain('admin_approve_'.$order->id);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'addClient'));
});

it('leaves the order pending when the panel fails during auto approval', function () {
    aaSettings(['auto_approve_payments' => '1']);
    aaFakeXui([
        'https://1.2.3.4:2053/*panel/api/inbounds/addClient' => Http::response(['success' => false, 'msg' => 'panel down'], 500),
        'https://1.2.3.4:2053/*panel/inbound/addClient' => Http::response(['success' => false, 'msg' => 'panel down'], 500),
        'https://1.2.3.4:2053/*xui/inbound/addClient' => Http::response(['success' => false, 'msg' => 'panel down'], 500),
    ]);

    $order = aaOrder(aaUser(), aaPlan(), aaServer());

    expect(app(OrderApprovalService::class)->approveAutomatically($order))->toBeFalse()
        ->and($order->fresh()->status)->toBe('pending')
        ->and($order->fresh()->config_details)->toBeNull();
});

it('still supports manual approval through the telegram callback', function () {
    $telegram = fakeTelegram();
    aaSettings();
    aaFakeXui();

    $order = aaOrder(aaUser(), aaPlan(), aaServer());

    $controller = new WebhookController();
    $callbackQuery = new class
    {
        public function getId(): string
        {
            return 'callback-1';
        }
    };

    $method = new ReflectionMethod($controller, 'handleAdminApproveCallback');
    $method->setAccessible(true);
    $method->invoke($controller, $callbackQuery, 'admin_approve_'.$order->id, '999', 1);

    expect($order->fresh()->status)->toBe('paid');
});

it('disables the original subscription when a paid renewal is rejected', function () {
    $telegram = fakeTelegram();
    aaSettings();
    aaFakeXui([
        'https://1.2.3.4:2053/*panel/api/inbounds/get/*' => Http::response(aaClientsResponse('aa-renew-user'), 200),
    ]);

    $user = aaUser(['telegram_chat_id' => '777']);
    $plan = aaPlan();
    $server = aaServer(['current_users' => 5]);

    $original = aaOrder($user, $plan, $server, [
        'status' => 'paid',
        'panel_username' => 'aa-renew-user',
        'config_details' => 'vless://original',
        'expires_at' => now()->addDays(10),
    ]);

    $renewal = aaOrder($user, $plan, $server, [
        'status' => 'paid',
        'server_id' => null,
        'renews_order_id' => $original->id,
        'panel_username' => null,
    ]);

    $controller = new WebhookController();
    $method = new ReflectionMethod($controller, 'executeRejection');
    $method->setAccessible(true);
    $method->invoke($controller, $renewal->id, '999', 'رسید جعلی');

    expect($renewal->fresh()->status)->toBe('rejected')
        ->and((int) $server->fresh()->current_users)->toBe(5);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'updateClient/client-uuid'));

    $messages = $telegram->payloadsFor('sendMessage');
    expect(collect($messages)->contains(fn ($payload) => str_contains($payload['text'] ?? '', 'رد شد')))->toBeTrue();
});

it('takes the balance back when a paid wallet top-up is rejected', function () {
    $telegram = fakeTelegram();
    aaSettings();

    $user = aaUser(['telegram_chat_id' => '777', 'balance' => 50000]);

    $topUp = Order::create([
        'user_id' => $user->id,
        'plan_id' => null,
        'status' => 'paid',
        'source' => 'web',
        'amount' => 50000,
        'payment_method' => 'card',
    ]);

    $controller = new WebhookController();
    $method = new ReflectionMethod($controller, 'executeRejection');
    $method->setAccessible(true);
    $method->invoke($controller, $topUp->id, '999', 'فیش نامعتبر');

    expect($topUp->fresh()->status)->toBe('rejected')
        ->and((int) $user->fresh()->balance)->toBe(0)
        ->and(\App\Models\Transaction::where('order_id', $topUp->id)
            ->where('type', 'withdraw')
            ->count())->toBe(1);
});
