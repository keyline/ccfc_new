<?php

namespace Tests\Feature;

use App\Http\Controllers\Member\PaymentController;
use App\Models\User;
use App\Services\ClubmanMemberLookup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayuMemberAccessTest extends TestCase
{
    /** @dataProvider members */
    public function test_all_members_reach_payment_validation(string $code): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('user_code');
            $table->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'user_code' => $code]);
        session(['LoggedMember' => 1]);
        $lookup = \Mockery::mock(ClubmanMemberLookup::class);
        $lookup->shouldReceive('minimumPaymentAmount')->once()->andReturn(1.0);

        $this->expectException(ValidationException::class);
        (new PaymentController())->payment(Request::create('/member/payment', 'POST'), $lookup);
    }

    public static function members(): array
    {
        return [['B47CEO'], ['M1'], ['b47ceo']];
    }
}
