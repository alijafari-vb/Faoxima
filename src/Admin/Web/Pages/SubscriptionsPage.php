<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use PDO;
use PDOException;
use Throwable;

final class SubscriptionsPage
{
    public static function find(PDO $pdo, string $id): ?array
    {
        $select = $pdo->prepare('SELECT * FROM invoice WHERE id_invoice = ? AND BINARY id_invoice = ? AND ' . ServiceSearch::ADMIN_STATUS . ' LIMIT 2');
        $select->execute([$id, $id]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public static function listing(PDO $pdo, string $owner, string $search, string $status, string $location, int $page, int $perPage = 20): array
    {
        $where = ServiceSearch::ADMIN_STATUS;
        $params = [];
        if ($owner !== '') {
            $where .= ' AND id_user = :owner';
            $params[':owner'] = $owner;
        }
        if ($status !== '') {
            $where .= ' AND Status = :status';
            $params[':status'] = $status;
        }
        if ($location !== '') {
            $where .= ' AND Service_location = :location';
            $params[':location'] = $location;
        }
        if ($search !== '') {
            if ((str_starts_with($search, '@') || preg_match('~^https?://(?:www\.)?(?:t\.me|telegram\.me)/~i', $search))
                && ($telegram = ServiceSearch::telegramUsername($search)) !== null) {
                $condition = 'BINARY id_user IN (SELECT BINARY id FROM user WHERE username = :tg_name)';
                $searchParams = [':tg_name' => $telegram];
            } elseif (str_starts_with(strtolower($search), 'tg:')) {
                $condition = 'id_user = :tg_id';
                $searchParams = [':tg_id' => ServiceSearch::numericId(substr($search, 3))];
            } else {
                [$condition, $searchParams] = ServiceSearch::condition($pdo, $search, $where, $params);
                if (($telegramId = ServiceSearch::numericId($search)) !== null) {
                    $exact = $pdo->prepare("SELECT 1 FROM invoice WHERE $where AND ($condition) LIMIT 1");
                    $exact->execute($params + $searchParams);
                    if ($exact->fetchColumn() === false) {
                        $condition = 'id_user = :tg_id';
                        $searchParams = [':tg_id' => $telegramId];
                    }
                }
            }
            $where .= " AND ($condition)";
            $params += $searchParams;
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $select = $pdo->prepare("SELECT id_invoice, id_user, username, Service_location, Status, user_info,
            (SELECT u.username FROM user u WHERE BINARY u.id = BINARY invoice.id_user LIMIT 1) AS owner_username
            FROM invoice WHERE $where ORDER BY time_sell DESC, id_invoice DESC LIMIT :size OFFSET :start");
        foreach ($params as $name => $value) {
            $select->bindValue($name, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        }
        $select->bindValue(':size', $perPage, PDO::PARAM_INT);
        $select->bindValue(':start', ($page - 1) * $perPage, PDO::PARAM_INT);
        $select->execute();
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        if ($search !== '') {
            $rows = ServiceSearch::addPanelIds($pdo, $rows);
        }
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    public static function panel(array $invoice): array
    {
        $panel = Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        return is_array($panel) ? $panel : [];
    }

    public static function snapshot(PDO $pdo, object $provider, array $invoice, array $panel): array
    {
        if ($panel === []) {
            return ['state' => 'unavailable'];
        }
        if (($panel['type'] ?? '') === 'Manualsale'
            || ($panel['national_net_status'] ?? '') === 'on_national_net') {
            return ['state' => 'unsupported'];
        }
        if (SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return ['state' => 'ambiguous'];
        }
        try {
            $live = $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
            $snapshot = ProviderState::snapshotFromDatauser($live, (string) $panel['type']);
        } catch (Throwable $error) {
            return ['state' => 'unavailable'];
        }
        if (empty($snapshot['exists'])) {
            $httpCode = (int) ($live['http_code'] ?? 0);
            return ['state' => $httpCode === 404 || ($httpCode < 400 && !empty($snapshot['ok'])) ? 'missing' : 'unavailable'];
        }
        if ($snapshot['username'] !== $invoice['username']) {
            return ['state' => 'unavailable'];
        }
        $link = $live['subscription_url'] ?? null;
        $snapshot['raw'] = array_intersect_key($snapshot['raw'], ['paused_by' => true]);
        return ['state' => 'live', 'checked_at' => time(), 'panel_user_id' => ServiceSearch::numericId($live['panel_user_id'] ?? null),
            'online_at' => is_scalar($live['online_at'] ?? null) ? (string) $live['online_at'] : '',
            'link' => ServiceDelivery::rxValidSubscriptionUrl($link) ? ServiceDelivery::rxNormalizeSubscriptionUrl($link) : ''] + $snapshot;
    }

    public static function detailsHistory(PDO $pdo, string $id): array
    {
        $reservations = self::optionalRows($pdo, 'SELECT id, status, new_limit_gb, time_day FROM queued_renewal
            WHERE id_invoice = ? AND BINARY id_invoice = ? AND status IN (' . ReservationStore::unresolvedSql() . ') ORDER BY id DESC LIMIT 5', [$id, $id]);
        $history = self::optionalRows($pdo, "SELECT op_id, state, before_state, target_state, result_state, finalize_context, finalize_state, updated_at
            FROM renewal_operation WHERE service_key = ? AND BINARY id_invoice = ? AND source = 'admin' ORDER BY id DESC LIMIT 20",
            [ReservationStore::serviceKey($id, '', ''), $id]);
        $status = self::optionalRows($pdo, "SELECT time, status, output FROM service_other
            WHERE type = 'admin_subscription_status' AND BINARY value = ? ORDER BY id DESC LIMIT 20", [$id]);
        return ['reservations' => $reservations, 'renewals' => $history, 'status' => $status];
    }

    private static function optionalRows(PDO $pdo, string $sql, array $params): array
    {
        try {
            $query = $pdo->prepare($sql);
            $query->execute($params);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if (!in_array($error->getCode(), ['42S02', '42S22'], true)) {
                throw $error;
            }
            return [];
        }
    }

    public static function statuses(): array
    {
        return [
            'active' => 'فعال', 'sendedwarn' => 'هشدار پایانی', 'disabled' => 'غیرفعال',
            'disablebyadmin' => 'غیرفعال توسط مدیر', 'end_of_time' => 'اتمام زمان', 'expired' => 'اتمام زمان',
            'end_of_volume' => 'اتمام حجم', 'limited' => 'اتمام حجم', 'send_on_hold' => 'در انتظار اولین اتصال',
            'on_hold' => 'در انتظار اولین اتصال', 'disabledn' => 'ناموجود در پنل',
        ];
    }
}
