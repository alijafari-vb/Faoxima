<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

final class TimeRangesHandler extends \Faoxima\Api\Handlers\BaseHandler
{


    public function handle(): void
    {
        $this->requireMethod('GET');

        global $textbotlang;

        $codePanel = $this->resolveCountryId();
        if ($codePanel === '') {
            \Faoxima\Api\Runtime\Response::badRequest('country_id is required');
        }
        $panel = $this->loadPanelByCode($codePanel);
        if (\Faoxima\Services\Panels\Drivers\JovadPanel::jovadMiniAppReject($panel)) {
            return;
        }
        if (!\Faoxima\Services\Panels\PanelFeatures::panel_feature_enabled($panel, 'categorytime')) {
            \Faoxima\Api\Runtime\Response::ok([]);
        }

        $userAgent = $this->user['agent'] ?? 'f';
        $rawTimes = array_map('strval', array_column(\Faoxima\Api\Runtime\Db::fetchAll(
            "SELECT Service_time FROM product WHERE (FIND_IN_SET(:location, Location) > 0 OR Location = '/all') AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))",
            [':location' => $panel['name_panel'], ':agent' => $userAgent]
        ), 'Service_time'));
        $times = array_unique(array_map('intval', array_filter($rawTimes, 'ctype_digit')));
        sort($times, SORT_NUMERIC);
        $list = [];
        foreach ($times as $days) {
            $list[] = [
                'id' => 0,
                'name' => $days === 0 ? ($textbotlang['Admin']['month']['unlimited'] ?? 'نامحدود') : "$days روز",
                'day' => $days,
            ];
        }

        \Faoxima\Api\Runtime\Response::ok($list);
    }
}

