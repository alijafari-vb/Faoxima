<?php
use Faoxima\Admin\Web\Pages\SubscriptionWorkspace;
use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionTransfer;
use Faoxima\Services\Subscriptions\SubscriptionAccess;
use Faoxima\Services\Subscriptions\RelocationPolicy;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use Faoxima\Services\Fulfillment\DeliveryState;

$workspaceScope = SubscriptionWorkspace::scope($invoice);
$workspaceTokens = array_filter($_SESSION['fx_sub_workspace_tokens'] ?? [], static fn(array $v): bool => ($v['until'] ?? 0) > time());
$workspaceActions = ['workspace_note','workspace_qr','workspace_send','workspace_transfer','workspace_rotate','workspace_move'];
$workspaceReady = false;
$workspaceNotes = $workspaceSamples = [];
try {
    $workspaceNotes = SubscriptionWorkspace::notes($pdo, $invoice);
    SubscriptionWorkspace::record($pdo, $invoice, $snapshot);
    $workspaceSamples = SubscriptionWorkspace::samples($pdo, $invoice);
    $workspaceReady = true;
} catch (Throwable $e) {
    error_log('[subscription workspace] storage unavailable: ' . $e::class);
}
$workspaceDestinations = [];
$workspaceOwner = $workspaceSetting = [];
if ($workspaceReady && SubscriptionWorkspace::verifiedIdentity($invoice, $snapshot) && $snapshot['status'] === 'active') {
    try {
        $ownerQuery = $pdo->prepare('SELECT * FROM user WHERE id = ?');
        $ownerQuery->execute([$invoice['id_user']]);
        $workspaceOwner = $ownerQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        $workspaceSetting = $pdo->query('SELECT * FROM setting LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($workspaceOwner !== [] && $workspaceSetting !== [] && RelocationPolicy::quote($workspaceSetting, $workspaceOwner, [])['limit_left'] !== 0) {
            foreach (RelocationPolicy::destinations($pdo, $panel, $workspaceOwner, false) as $destination) {
                $workspaceDestinations[(string)$destination['code_panel']] = [
                    'panel'=>$destination, 'price'=>RelocationPolicy::quote($workspaceSetting, $workspaceOwner, $destination)['price'],
                ];
            }
        }
    } catch (Throwable $e) {
        $workspaceDestinations = [];
    }
}
if (in_array($action, $workspaceActions, true)) {
    $key = $input($_POST, 'workspace_token');
    $entry = $workspaceTokens[$key] ?? [];
    unset($workspaceTokens[$key]);
    $_SESSION['fx_sub_workspace_tokens'] = $workspaceTokens;
    $feedback = ['error' => 'درخواست معتبر نیست یا منقضی شده است. صفحه را دوباره باز کنید.'];
    $confirmed = $input($_POST, 'confirmed') === '1';
    $ownerId = (string) $invoice['id_user'];
    $valid = $workspaceReady && ($entry['scope'] ?? '') === $workspaceScope && ($entry['admin'] ?? '') === $adminId && ($entry['action'] ?? '') === $action;
    $back = $detailUrl;
    if ($valid) {
        try {
            if ($action === 'workspace_note') {
                $feedback = SubscriptionWorkspace::addNote($pdo, $invoice, $adminId, $input($_POST, 'note'))
                    ? ['success'=>'یادداشت خصوصی ثبت شد.'] : ['error'=>'یادداشت باید بین ۱ تا ۱۰۰۰ نویسه و بدون لینک باشد.'];
            } elseif ($confirmed && SubscriptionWorkspace::verifiedIdentity($invoice, $snapshot)) {
                if ($action === 'workspace_transfer') {
                    $recipient = ServiceSearch::numericId($input($_POST, 'recipient'));
                    if ($recipient !== null && $recipient !== $ownerId) {
                        $feedback = ['error'=>'انتقال تأیید نشد. سوابق را بررسی کنید.'];
                        // Record the actor and intent before calling the existing locked transfer flow.
                        SubscriptionWorkspace::addNote($pdo, $invoice, $adminId, 'درخواست انتقال مالکیت به ' . $recipient);
                        $result = SubscriptionTransfer::toUser($pdo, $provider, $invoice, $ownerId, $recipient);
                        if ($result === '') {
                            $feedback = ['success'=>'مالکیت اشتراک منتقل شد.'];
                            $back = $url(['id'=>$id, 'owner'=>$recipient]);
                        } else {
                            $feedback = ['error'=>$result];
                        }
                    } else {
                        $feedback = ['error'=>'شناسهٔ کاربر مقصد معتبر نیست.'];
                    }
                } elseif ($action === 'workspace_move') {
                    $destinationCode = $input($_POST, 'destination');
                    $target = $workspaceDestinations[$destinationCode] ?? null;
                    if ($target !== null && isset($entry['quotes'][$destinationCode]) && $entry['quotes'][$destinationCode] === $target['price']) {
                        $remote = $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', $id);
                        $payload = RelocationPolicy::provisioning($pdo, $invoice, $workspaceOwner, $target['panel'], is_array($remote) ? $remote : []);
                        if (isset($payload['error'])) {
                            $feedback = ['error'=>$payload['error']];
                        } else {
                            SubscriptionWorkspace::addNote($pdo, $invoice, $adminId, 'درخواست تغییر موقعیت اشتراک');
                            $result = SubscriptionRelocation::move($pdo, $provider, $invoice, $workspaceOwner, $panel, $target['panel'], $payload, $target['price'], $workspaceSetting);
                            $reference = (string)($result['operation_id'] ?? '');
                            $feedback = isset($result['error'])
                                ? ['error'=>$result['error'] . ' ' . $reference]
                                : ['success'=>'موقعیت اشتراک تغییر کرد. شماره پیگیری: ' . $reference];
                            if (!isset($result['error'])) $back = $url(['id'=>$id, 'owner'=>$ownerId]);
                        }
                    } else {
                        $feedback = ['error'=>'مقصد یا هزینه تغییر کرده است. صفحه را دوباره باز کنید.'];
                    }
                } elseif ($action === 'workspace_rotate' && ($panel['type'] ?? '') === 'rebecca'
                    && in_array($snapshot['status'], ['active','limited','expired'], true)) {
                    SubscriptionWorkspace::addNote($pdo, $invoice, $adminId, 'درخواست بازنشانی لینک اتصال');
                    try {
                        $rotated = SubscriptionAccess::rotate($pdo, $provider, $invoice, $panel);
                        $feedback = ($rotated['status'] ?? '') === 'successful'
                            ? ['success'=>'لینک اتصال تغییر کرد. لینک جدید را از جزئیات دریافت کنید.']
                            : ['notice'=>'تعویض لینک تأیید نشد؛ قبل از تکرار بررسی کنید.'];
                    } finally {
                        SubscriptionInvoice::releaseChange($pdo, $id);
                    }
                } elseif (SubscriptionInvoice::holdChange($pdo, $id)) {
                    try {
                        $current = SubscriptionsPage::find($pdo, $id);
                        if ($current !== null && SubscriptionWorkspace::scope($current) === $workspaceScope) {
                            $fresh = SubscriptionsPage::snapshot($pdo, $provider, $current, SubscriptionsPage::panel($current));
                            if (SubscriptionWorkspace::verifiedIdentity($current, $fresh) && $fresh['link'] !== '') {
                                if ($action === 'workspace_qr') {
                                    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
                                    $qr = (new \Endroid\QrCode\Builder\Builder(
                                        writer: new \Endroid\QrCode\Writer\PngWriter(),
                                        data: $fresh['link'], size: 400, margin: 20
                                    ))->build();
                                    header('Content-Type: image/png');
                                    header('Content-Disposition: inline; filename="subscription-qr.png"');
                                    header('X-Content-Type-Options: nosniff');
                                    $binary = $qr->getString();
                                    SubscriptionInvoice::releaseChange($pdo, $id);
                                    echo $binary;
                                    exit;
                                }
                                if ($action === 'workspace_send') {
                                    require_once dirname(__DIR__, 3) . '/botapi.php';
                                    require_once dirname(__DIR__, 3) . '/function.php';
                                    SubscriptionWorkspace::addNote($pdo, $current, $adminId, 'درخواست ارسال لینک به مالک فعلی');
                                    $delivery = sendmessage($ownerId, 'لینک اتصال اشتراک شما:' . "\n" . htmlspecialchars($fresh['link'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), null, 'HTML');
                                    $state = DeliveryState::deliveryResultState($delivery);
                                    $feedback = match ($state) {
                                        'confirmed' => ['success'=>'ارسال لینک تأیید شد.'],
                                        'failed' => ['error'=>'ارسال لینک ناموفق بود.'],
                                        default => ['notice'=>'نتیجه ارسال قطعی نیست؛ پیش از ارسال مجدد بررسی کنید.'],
                                    };
                                }
                            }
                        }
                    } finally {
                        SubscriptionInvoice::releaseChange($pdo, $id);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[subscription workspace] action failed: ' . $e::class);
            $feedback = ['error'=>'عملیات تأیید نشد؛ وضعیت اشتراک را بررسی کنید.'];
        }
    }
    $_SESSION['fx_subscription_feedback'] = ['id'=>$id, 'messages'=>$feedback];
    header('Location: ' . $back, true, 303);
    exit;
}
$workspaceFormTokens = [];
foreach ($workspaceActions as $workspaceAction) {
    $workspaceFormTokens[$workspaceAction] = $token = bin2hex(random_bytes(24));
    $workspaceTokens[$token] = ['scope'=>$workspaceScope, 'admin'=>$adminId, 'action'=>$workspaceAction, 'until'=>time()+900, 'quotes'=>$workspaceAction === 'workspace_move' ? array_map(static fn(array $d): int => $d['price'], $workspaceDestinations) : []];
}
$_SESSION['fx_sub_workspace_tokens'] = array_slice($workspaceTokens, -32, null, true);
