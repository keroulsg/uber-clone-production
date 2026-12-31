<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\EgyptianNationalId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The national ID is the identity key: required, well formed, and one account
 * per number.
 */
class NationalIdTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $over = []): array
    {
        return array_merge([
            'name_parts' => ['محمد', 'أحمد', 'علي', 'حسن'],
            'national_id' => $this->freshNationalId(),
            'email' => 'nid'.uniqid().'@example.com',
            'phone' => '010'.random_int(10000000, 99999999),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'rider',
        ], $over);
    }

    public function test_a_well_formed_number_registers_and_is_stored(): void
    {
        $nid = $this->freshNationalId();

        $this->postJson('/api/v1/auth/register', $this->payload(['national_id' => $nid]))
            ->assertCreated()
            ->assertJsonPath('data.user.nationalId', $nid);

        $user = User::where('national_id', $nid)->first();
        $this->assertNotNull($user);
        // The four parts are kept, and the full name is what they spell.
        $this->assertSame(['محمد', 'أحمد', 'علي', 'حسن'], $user->name_parts);
        $this->assertSame('محمد أحمد علي حسن', $user->name);
    }

    public function test_the_number_is_required(): void
    {
        $payload = $this->payload();
        unset($payload['national_id']);

        $this->postJson('/api/v1/auth/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('national_id');
    }

    public function test_thirteen_digits_is_not_enough(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload(['national_id' => substr($this->freshNationalId(), 0, 13)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('national_id');
    }

    public function test_a_wrong_check_digit_is_refused(): void
    {
        $nid = $this->freshNationalId();
        // Flip the last digit to something that is not the check digit.
        $wrong = substr($nid, 0, 13).(((int) $nid[13] + 3) % 10);

        $this->postJson('/api/v1/auth/register', $this->payload(['national_id' => $wrong]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('national_id');
    }

    public function test_a_birth_date_that_never_existed_is_refused(): void
    {
        $nid = '2990230'.substr($this->freshNationalId(), 7); // 30 February 1999

        $validator = validator(['nid' => $nid], ['nid' => [new EgyptianNationalId]]);
        $this->assertTrue($validator->fails(), '30 February must be refused');
    }

    public function test_one_account_per_number(): void
    {
        $nid = $this->freshNationalId();

        $this->postJson('/api/v1/auth/register', $this->payload(['national_id' => $nid]))->assertCreated();

        $this->postJson('/api/v1/auth/register', $this->payload(['national_id' => $nid]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('national_id');

        $this->assertSame(1, User::where('national_id', $nid)->count());
    }

    public function test_the_rule_reads_the_birth_date_and_gender_off_the_number(): void
    {
        $parts = EgyptianNationalId::parts($this->nationalId(1));

        $this->assertSame('1999-04-15', $parts['birth_date']);
        $this->assertSame('21', $parts['governorate']);
        $this->assertSame('male', $parts['gender']); // serial 0001, odd third digit
    }

    public function test_the_rule_accepts_every_check_digit_the_community_accepts(): void
    {
        // The mod-11 rule is not published; when the sum divides by 11 the
        // community reads the digit as 0 or as 1, so both must pass.
        $rule = new EgyptianNationalId;
        $base = '299041521000';
        $weights = [2, 7, 6, 5, 4, 3, 2, 7, 6, 5, 4, 3, 2];

        foreach (['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'] as $serialThird) {
            $thirteen = $base.$serialThird;
            $sum = 0;
            for ($i = 0; $i < 13; $i++) {
                $sum += (int) $thirteen[$i] * $weights[$i];
            }
            if ($sum % 11 !== 0) {
                continue;
            }

            $this->assertTrue($rule->checkDigitOk($thirteen.'0'), 'remainder 0 must accept 0');
            $this->assertTrue($rule->checkDigitOk($thirteen.'1'), 'remainder 0 must accept 1');
        }
    }
}
