<?php

namespace App\Http\Controllers\Member;

use Illuminate\Http\Request;
use Tzsk\Payu\Actions\Actionable;

class PayuStatusController extends \Tzsk\Payu\Controllers\StatusController
{
    protected function handler(Request $request): Actionable
    {
        return $request->input('urlType') === 'successful'
            ? new \App\Services\PayuSuccessResponse($request)
            : parent::handler($request);
    }
}
