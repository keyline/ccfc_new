<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V2\Member\ApiController;
use Illuminate\Http\Request;
use Tests\TestCase;

class MemberApiUnauthorizedStatusTest extends TestCase
{
    /**
     * @dataProvider tokens
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_invalid_token_returns_401_without_a_type_error(string $token): void
    {
        $controller = new class extends ApiController {
            public $result;
            public function response_to_json($success = true, $message = 'success', $data = null, $extraField = null, $extraData = null)
            {
                $this->result = ['status' => $success, 'message' => $message];
            }
        };
        $request = Request::create('/unread-count', 'GET', [], [], [], [
            'HTTP_KEY' => 'facb6e0a6fcbe200dca2fb60dec75be7', 'HTTP_AUTHORIZATION' => $token,
        ]);
        $controller->getUnreadNotificationCount($request);
        $this->assertSame(401, http_response_code());
        $this->assertFalse($controller->result['status']);
    }

    public static function tokens(): array { return [['invalid-token'], ['']]; }
}
