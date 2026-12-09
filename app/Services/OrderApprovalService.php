<?php

namespace App\Services;

use App\Events\OrderPaid;
use App\Models\Inbound;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Telegram\Bot\Laravel\Facades\Telegram;

/**
 * Approves a pending paid order: marks it paid and provisions (or renews) the
 * subscription on the selected panel.
 *
 * The body of approve() is the approval routine that used to live inline in
 * Modules\TelegramBot\Http\Controllers\WebhookController::handleAdminApproveCallback.
 * It is shared by:
 *  - the Telegram admin "approve" callback (manual review), and
 *  - automatic approval of card-to-card receipts when the
 *    `auto_approve_payments` setting is enabled.
 *
 * Keeping one implementation is deliberate: the panel/server selection rules
 * (MultiServer row first, legacy settings only as a fallback) are subtle and
 * used to drift between copies.
 */
class OrderApprovalService
{
    /**
     * Is automatic payment approval enabled in the admin panel?
     */
    public static function autoApproveEnabled(): bool
    {
        $value = Setting::query()->where('key', 'auto_approve_payments')->value('value');

        return filter_var(Setting::normalizeValue($value), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Approve an order and provision the service.
     *
     * @return array{approved: bool, service_activated: bool}
     *
     * @throws \Throwable when the panel rejects the provisioning request; the
     *                    order is then left pending inside the failed
     *                    transaction so an administrator can retry.
     */
    public function approve(Order $order): array
    {
        $serviceActivated = false;

        DB::transaction(function () use ($order, &$serviceActivated) {
        $settings = Setting::all()->pluck('value', 'key');
        $user = $order->user;
        $plan = $order->plan;

        // --- Wallet top-up ---
        if (!$plan) {
            $order->update(['status' => 'paid', 'payment_method' => $order->payment_method ?: 'card']);
            $user->increment('balance', $order->amount);
            Transaction::create([
                'user_id' => $user->id, 'order_id' => $order->id,
                'amount' => $order->amount, 'type' => 'deposit',
                'status' => 'completed', 'description' => "شارژ کیف پول (تایید تلگرامی)"
            ]);
            // Notify user
            if ($user->telegram_chat_id) {
                $msg = "✅ کیف پول شما شارژ شد.\nمبلغ: " . number_format($order->amount) . " تومان\nموجودی: " . number_format($user->fresh()->balance) . " تومان";
                Telegram::setAccessToken($settings->get('telegram_bot_token'));
                Telegram::sendMessage(['chat_id' => $user->telegram_chat_id, 'text' => $msg, 'parse_mode' => 'Markdown']);
            }
            // Edit admin message
            return;
        }

        // --- Purchase / Renewal ---
        $isRenewal = (bool) $order->renews_order_id;
        $originalOrder = $isRenewal ? Order::find($order->renews_order_id) : null;

        if ($isRenewal && !$originalOrder) {
            throw new \Exception('سفارش اصلی برای تمدید یافت نشد.');
        }

        $uniqueUsername = ($isRenewal && $originalOrder?->panel_username)
            ? $originalOrder->panel_username
            : ($order->panel_username ?? ClientNamingService::generate($user->id, $isRenewal ? $originalOrder->id : $order->id));
        $uniqueUsername = trim($uniqueUsername);

        // ✅ چه خرید جدید چه تمدید: تاریخ انقضای جدید از لحظه فعال‌سازی به‌مدت
        // پکیج انتخابی محاسبه می‌شود تا روزهای اعتبار اشتراک دقیقاً برابر با
        // بسته باشد (مثل حجم ترافیک که با مقدار پکیج جایگزین می‌شود).
        $newExpiresAt = now()->addDays($plan->duration_days);

        // Determine panel/server
        $panelType = Setting::normalizeValue($settings->get('panel_type'));
        if (empty($panelType)) {
            // اگر نوع پنل در تنظیمات ذخیره نشده، از روی مقادیر موجود حدس بزن
            $hasXui = !empty($settings->get('xui_host')) && !empty($settings->get('xui_user')) && !empty($settings->get('xui_pass'));
            $hasMarzban = !empty($settings->get('marzban_host'));
            $panelType = $hasXui ? 'xui' : ($hasMarzban ? 'marzban' : 'xui');
        }
        $panelType = strtolower((string) $panelType);
        if ($panelType === 'sanaei') $panelType = 'xui';

        $targetServer = null;
        $targetServerId = $order->server_id;
        if (!$targetServerId && $isRenewal && $originalOrder) {
            $targetServerId = $originalOrder->server_id;
        }

        $xuiHost = $settings->get('xui_host');
        $xuiUser = $settings->get('xui_user');
        $xuiPass = $settings->get('xui_pass');
        $inboundId = (int)$settings->get('xui_default_inbound_id');
        $marzbanHost = $settings->get('marzban_host');
        $marzbanUser = $settings->get('marzban_sudo_username');
        $marzbanPass = $settings->get('marzban_sudo_password');
        $marzbanNode = $settings->get('marzban_node_hostname');

        $pasarguardHost = $settings->get('pasarguard_host');
        $pasarguardUser = $settings->get('pasarguard_username');
        $pasarguardPass = $settings->get('pasarguard_password');
        $pasarguardNode = $settings->get('pasarguard_node_hostname');

        // Default server fallback
        if (!$targetServerId && class_exists('Modules\\MultiServer\\Models\\Server')) {
            $defaultServer = \Modules\MultiServer\Models\Server::where('is_active', true)
                ->whereRaw('current_users < capacity')->first()
                ?: \Modules\MultiServer\Models\Server::where('is_active', true)->first();
            if ($defaultServer) {
                $targetServerId = $defaultServer->id;
                $order->server_id = $targetServerId;
                $order->save();
            }
        }

        if ($targetServerId && class_exists('Modules\\MultiServer\\Models\\Server')) {
            $targetServer = \Modules\MultiServer\Models\Server::find($targetServerId);
            if ($targetServer && $targetServer->is_active) {
                $panelType = strtolower($targetServer->type ?? 'xui');
                if ($panelType === 'sanaei') $panelType = 'xui';
                if ($panelType === 'pasarguard') {
                    $pasarguardHost = $targetServer->full_host;
                    $pasarguardUser = $targetServer->username;
                    $pasarguardPass = $targetServer->password;
                    $pasarguardNode = $targetServer->pasarguard_node_hostname ?? $pasarguardHost;
                } elseif ($panelType === 'marzban') {
                    $marzbanHost = $targetServer->full_host;
                    $marzbanUser = $targetServer->username;
                    $marzbanPass = $targetServer->password;
                    $marzbanNode = $targetServer->marzban_node_hostname ?? $marzbanHost;
                } else {
                    $xuiHost = $targetServer->full_host;
                    $xuiUser = $targetServer->username;
                    $xuiPass = $targetServer->password;
                    $inboundId = $targetServer->inbound_id;
                }
            }
        }

        $success = false;
        $finalConfig = '';
        $finalUuid = null;
        $finalSubId = null;

        if ($panelType === 'pasarguard') {
            $pasarguard = new PasarGuardService(
                (string)($pasarguardHost ?? ''), (string)($pasarguardUser ?? ''),
                (string)($pasarguardPass ?? ''), (string)($pasarguardNode ?? '')
            );
            $userData = ['expire' => $newExpiresAt->getTimestamp(), 'data_limit' => $plan->volume_gb * 1073741824];
            if ($isRenewal) {
                $response = $pasarguard->updateUser($uniqueUsername, $userData);
                $pasarguard->resetUserTraffic($uniqueUsername);
            } else {
                $response = $pasarguard->createUser(array_merge($userData, ['username' => $uniqueUsername]));
            }
            if ($response && (isset($response['subscription_url']) || isset($response['username']))) {
                $finalConfig = $pasarguard->generateSubscriptionLink($response);
                $success = true;
            } else throw new \Exception('خطا در PasarGuard');
        } elseif ($panelType === 'marzban') {
            $marzban = new MarzbanService(
                (string)($marzbanHost ?? ''), (string)($marzbanUser ?? ''),
                (string)($marzbanPass ?? ''), (string)($marzbanNode ?? '')
            );
            $userData = ['expire' => $newExpiresAt->getTimestamp(), 'data_limit' => (int) ($plan->volume_gb * 1073741824)];
            if ($isRenewal) {
                $response = $marzban->updateUser($uniqueUsername, $userData);
                if ($response === null) {
                    // اگر کاربر در پنل مرزبان پیدا نشد (مثلاً حذف شده باشد)، دوباره می‌سازیم
                    Log::warning("Marzban renew (admin approve): update failed for {$uniqueUsername}, attempting to recreate the user.");
                    $response = $marzban->createUser(array_merge($userData, ['username' => $uniqueUsername]));
                } else {
                    $marzban->resetUserTraffic($uniqueUsername);
                }
            } else {
                $response = $marzban->createUser(array_merge($userData, ['username' => $uniqueUsername]));
            }
            if ($response && (isset($response['subscription_url']) || isset($response['username']))) {
                $finalConfig = $marzban->generateSubscriptionLink($response);
                $success = true;
            } else throw new \Exception('خطا در مرزبان');
        } elseif ($panelType === 'xui') {
            $xui = new XUIService($xuiHost, $xuiUser, $xuiPass);
            if (!$xui->login()) throw new \Exception('خطا در لاگین X-UI');

            $inboundData = null;
            if ($targetServer) {
                foreach ($xui->getInbounds() as $i) if ($i['id'] == $inboundId) { $inboundData = $i; break; }
            } else {
                $im = Inbound::whereJsonContains('inbound_data->id', (int)$inboundId)->first();
                if ($im) $inboundData = is_string($im->inbound_data) ? json_decode($im->inbound_data, true) : $im->inbound_data;
            }
            if (!$inboundData) throw new \Exception('اینباند یافت نشد.');

            $linkType = $targetServer ? ($targetServer->link_type ?? 'single') : $settings->get('xui_link_type', 'single');
            $clientData = ['email' => $uniqueUsername, 'total' => $plan->volume_gb * 1073741824, 'expiryTime' => $newExpiresAt->getTimestamp() * 1000];

            if ($isRenewal) {
                $clients = $xui->getClients($inboundData['id']);
                $client = collect($clients)->first(fn($c) => strtolower(trim($c['email'])) === strtolower(trim($uniqueUsername)));
                if (!$client) throw new \Exception("کاربر {$uniqueUsername} یافت نشد.");
                $clientData['id'] = $client['id'];
                $clientData['subId'] = $client['subId'] ?? Str::random(16);
                $upRes = $xui->updateClient($inboundData['id'], $client['id'], $clientData);
                if ($upRes && ($upRes['success'] ?? false)) {
                    $xui->resetClientTraffic($inboundData['id'], $uniqueUsername);
                    $finalUuid = $client['id'];
                    $finalSubId = $clientData['subId'];
                } else throw new \Exception('خطا در آپدیت کاربر');
            } else {
                if ($linkType === 'subscription') $clientData['subId'] = Str::random(16);
                $clients = $xui->getClients($inboundData['id']);
                $existingClient = collect($clients)->first(fn($c) => strtolower(trim($c['email'])) === strtolower(trim($uniqueUsername)));
                if ($existingClient) {
                    $clientData['id'] = $existingClient['id'];
                    $clientData['subId'] = $existingClient['subId'] ?? Str::random(16);
                    $upRes = $xui->updateClient($inboundData['id'], $existingClient['id'], $clientData);
                    if ($upRes && ($upRes['success'] ?? false)) {
                        $xui->resetClientTraffic($inboundData['id'], $uniqueUsername);
                        $finalUuid = $existingClient['id'];
                        $finalSubId = $clientData['subId'];
                    } else throw new \Exception('خطا در آپدیت کاربر موجود');
                } else {
                    $addRes = $xui->addClient($inboundData['id'], $clientData);
                    if ($addRes && ($addRes['success'] ?? false)) {
                        $finalUuid = $addRes['generated_uuid'] ?? json_decode($addRes['obj']['settings'], true)['clients'][0]['id'];
                        $finalSubId = $addRes['generated_subId'] ?? $clientData['subId'];
                        if ($targetServer) $targetServer->increment('current_users');
                    } else throw new \Exception('خطا در ساخت کاربر: ' . ($addRes['msg'] ?? 'Unknown'));
                }
            }

            $stream = json_decode($inboundData['streamSettings'] ?? '{}', true);
            $proto = $inboundData['protocol'] ?? 'vless';
            $port = $inboundData['port'] ?? 443;
            $addr = parse_url($xuiHost, PHP_URL_HOST);

            if ($linkType === 'subscription') {
                $subUrl = $targetServer ? ($targetServer->subscription_domain ?? $addr) : $settings->get('xui_subscription_url_base');
                $subPort = $targetServer ? ($targetServer->subscription_port ?? 2053) : '';
                $prot = ($targetServer && !$targetServer->is_https) ? 'http' : 'https';
                $base = rtrim($subUrl, '/');
                if ($subPort && !Str::contains($base, ":$subPort")) $base .= ":$subPort";
                if (!Str::startsWith($base, 'http')) $base = "$prot://$base";
                $finalConfig = "$base" . ($targetServer->subscription_path ?? '/sub/') . $finalSubId;
            } elseif ($linkType === 'tunnel') {
                $tunAddr = $targetServer->tunnel_address;
                $tunPort = $targetServer->tunnel_port ?? 443;
                $tls = filter_var($targetServer->tunnel_is_https, FILTER_VALIDATE_BOOLEAN);
                $p = ['type' => $stream['network'] ?? 'tcp'];
                if ($tls) { $p['security'] = 'tls'; $p['sni'] = $tunAddr; }
                else { $p['security'] = 'none'; if ($proto === 'vless') $p['encryption'] = 'none'; }
                if (($p['type'] ?? '') === 'ws') { $p['path'] = $stream['wsSettings']['path'] ?? '/'; $p['host'] = $stream['wsSettings']['headers']['Host'] ?? $tunAddr; }
                $remark = ($targetServer->location->flag ?? "🏳️") . "-" . $uniqueUsername;
                $qs = http_build_query($p);
                $finalConfig = "vless://{$finalUuid}@{$tunAddr}:{$tunPort}?{$qs}#" . rawurlencode($remark);
            } else {
                if (!$finalUuid) throw new \Exception("UUID پیدا نشد");
                $p = ['type' => $stream['network'] ?? 'tcp', 'security' => $stream['security'] ?? 'none'];
                if ($p['security'] === 'tls') $p['sni'] = $addr;
                $qs = http_build_query(array_filter($p));
                $finalConfig = "vless://{$finalUuid}@{$addr}:{$port}?{$qs}#" . rawurlencode($plan->name);
            }
            $success = true;
        }

        if (!$success) throw new \Exception('خطای ناشناخته در فعال‌سازی');

        // Save
        $dataToUpdate = [
            'config_details' => $finalConfig,
            'expires_at' => $newExpiresAt,
            'panel_username' => $uniqueUsername,
            'panel_client_id' => $finalUuid,
            'panel_sub_id' => $finalSubId,
            'plan_id' => $plan->id,
        ];
        if ($isRenewal) {
            $originalOrder->update($dataToUpdate);
        } else {
            $order->update($dataToUpdate);
        }
        $order->update(['status' => 'paid', 'payment_method' => $order->payment_method ?: 'card']);
        $desc = ($isRenewal ? "تمدید سرویس" : "خرید سرویس") . " {$plan->name} (تایید تلگرامی)";
        Transaction::create(['user_id' => $user->id, 'order_id' => $order->id, 'amount' => $plan->price, 'type' => 'purchase', 'status' => 'completed', 'description' => $desc]);

        $serviceActivated = true;

        // Edit admin notification message

        if (class_exists(OrderPaid::class)) {
            try { OrderPaid::dispatch($order); } catch (\Exception $e) {}
        }
        });

        return ['approved' => true, 'service_activated' => $serviceActivated];
    }

    /**
     * Approve a pending order when the admin enabled automatic approval.
     *
     * Failures are logged and swallowed on purpose: the receipt stays stored
     * and the order stays pending, so the existing manual approve/reject flow
     * still works when a panel is down or misconfigured.
     */
    public function approveAutomatically(Order $order): bool
    {
        if ($order->status !== 'pending' || ! static::autoApproveEnabled()) {
            return false;
        }

        try {
            $result = $this->approve($order);
        } catch (\Throwable $exception) {
            Log::error('Automatic payment approval failed; order left pending for manual review.', [
                'order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        if ($result['service_activated']) {
            app(TelegramOrderNotificationService::class)->sendServiceActivated($order->fresh());
        }

        Log::info('Payment approved automatically.', [
            'order_id' => $order->id,
            'service_activated' => $result['service_activated'],
        ]);

        return true;
    }
}
