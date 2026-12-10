<?php

namespace Tests;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Sms\ArraySmsSender;
use App\Modules\Notifications\Sms\SmsSender;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** Every test database starts with the real roles and permissions. */
    protected $seed = true;

    protected $seeder = RolesAndPermissionsSeeder::class;

    /**
     * Refuse to run against anything but a *_test database: RefreshDatabase
     * wipes whatever it's pointed at.
     */
    protected function setUpTraits()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! str_ends_with($database, '_test')) {
            throw new \RuntimeException("Tests must run on a *_test database, not [$database]. Check phpunit.xml / the environment.");
        }

        return parent::setUpTraits();
    }

    protected function userWithRole(RoleName $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    /** Headers for an API call as [user], with a real token. */
    protected function asUser(User $user): array
    {
        // The auth guard remembers the last user within one test; forget it
        // so this request really authenticates with the new token.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    /**
     * Asserts the database refuses [$write]. Runs it in a savepoint: in
     * PostgreSQL a failed statement aborts the surrounding transaction, which
     * would make every later check in the test fail (or pass) for the wrong
     * reason.
     */
    protected function assertDatabaseRejects(callable $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it should have refused.');
    }

    /** The test SMS driver (SMS_DRIVER=array in phpunit.xml): read what was "sent". */
    protected function sms(): ArraySmsSender
    {
        return $this->app->make(SmsSender::class);
    }

    /**
     * An approved seller business, its owner (with the seller role) and,
     * unless told otherwise, an active store they own.
     *
     * @return array{0: User, 1: Seller, 2: ?Store}
     */
    protected function approvedSeller(bool $withStore = true, string $name = 'متجر الاختبار'): array
    {
        $owner = $this->userWithRole(RoleName::Seller);
        $seller = new Seller([
            'owner_id' => $owner->id,
            'type' => 'individual',
            'legal_name' => 'بائع اختبار',
            'contact_phone' => $owner->phone,
            'city' => 'دمشق',
            'address' => 'عنوان اختبار',
        ]);
        $seller->forceFill(['status' => SellerStatus::Approved])->save();

        $store = null;
        if ($withStore) {
            $store = new Store(['name' => $name, 'slug' => 'test-'.$seller->id, 'city' => 'دمشق']);
            $store->seller()->associate($seller);
            $store->forceFill(['status' => StoreStatus::Active])->save();
            $store->members()->attach($owner->id, ['role' => StoreRole::Owner->value]);
        }

        return [$owner, $seller, $store];
    }
}
