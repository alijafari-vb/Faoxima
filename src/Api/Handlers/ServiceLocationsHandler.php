<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

final class ServiceLocationsHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('GET');

        $username = \Faoxima\Api\Runtime\Input::string($this->data, 'username');
        if ($username === '') {
            \Faoxima\Api\Runtime\Response::badRequest('username is required');
        }

        $invoice = $this->subscriptionInvoice($username);

        $source = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select', ['cache' => false]);
        if (!is_array($source) || $source === []) {
            \Faoxima\Api\Runtime\Response::fail(409, 'پنل فعلی اشتراک پیدا نشد.');
        }
        $policy = \Faoxima\Services\Subscriptions\RelocationPolicy::class;
        $limit = $policy::quote($this->setting, $this->user, []);
        $destinations = $limit['limit_left'] === 0 ? []
            : $policy::destinations(\Faoxima\Api\Runtime\Db::pdo(), $source, $this->user, true);
        $panels = array_map(fn (array $row): array => [
            'id' => (string) $row['code_panel'],
            'name' => (string) $row['name_panel'],
            'price' => $policy::quote($this->setting, $this->user, $row)['price'],
        ], $destinations);
        \Faoxima\Api\Runtime\Response::ok([
            'panels' => $panels,
            'source_panel' => $source['name_panel'],
            'is_free' => $limit['free_left'] > 0,
            'limit_left' => $limit['limit_left'],
        ]);
    }
}
