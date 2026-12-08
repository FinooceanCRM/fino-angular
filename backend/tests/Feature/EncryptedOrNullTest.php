<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EncryptedOrNullTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_value_from_another_app_key_reads_as_null_and_is_kept(): void
    {
        $affiliate = new Affiliate;
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('123456');
        $affiliate->setRawAttributes(['payout_account_number' => $foreign]);

        $this->assertNull($affiliate->payout_account_number);

        $affiliate->payout_account_number = null;
        $this->assertSame($foreign, $affiliate->getAttributes()['payout_account_number']);
    }

    public function test_values_round_trip_and_can_be_cleared(): void
    {
        $affiliate = new Affiliate;
        $affiliate->payout_account_number = '123456';

        $this->assertSame('123456', $affiliate->payout_account_number);

        $affiliate->payout_account_number = null;
        $this->assertNull($affiliate->payout_account_number);
    }
}
