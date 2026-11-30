<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Api\Runtime\Db;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\Response;
use Faoxima\Orders\Tracking\Operations;

final class OperationTrackingHandler extends BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');
        $reference = Operations::normalize(Input::string($this->data, 'reference'));
        if ($reference === null) {
            Response::badRequest('شمارهٔ پیگیری معتبر را وارد کنید.');
        }
        $result = Operations::find(Db::pdo(), (string) $this->user['id'], $reference);
        if ($result === null) {
            Response::notFound('عملیاتی با این شمارهٔ پیگیری پیدا نشد.');
        }
        Response::ok($result + ['label' => Operations::label($result['state'])]);
    }
}
