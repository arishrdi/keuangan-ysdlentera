<?php

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('resets only guardians whose password is not stored yet', function () {
    $missing = User::factory()->guardian()->create();
    $stored = User::factory()->guardian()->create();
    $stored->setPassword('lama1234')->save();
    $staff = User::factory()->treasurer()->create();
    $staffHash = $staff->password;

    $this->artisan('guardians:reset-passwords', ['--force' => true])->assertSuccessful();

    $missing->refresh();

    expect($missing->plain_password)->not->toBeNull()
        ->and(Hash::check($missing->plain_password, $missing->password))->toBeTrue()
        ->and($stored->refresh()->plain_password)->toBe('lama1234')
        ->and($staff->refresh()->password)->toBe($staffHash)
        ->and(ActivityLog::query()->where('action', 'guardian.passwords_reset')->exists())->toBeTrue();
});

it('resets every guardian to the same password with --all', function () {
    $guardians = User::factory()->guardian()->count(2)->create();
    $guardians[0]->setPassword('lama1234')->save();

    $this->artisan('guardians:reset-passwords', ['--all' => true, '--password' => 'wali2026', '--force' => true])
        ->assertSuccessful();

    foreach ($guardians as $guardian) {
        $guardian->refresh();

        expect($guardian->plain_password)->toBe('wali2026')
            ->and(Hash::check('wali2026', $guardian->password))->toBeTrue();
    }
});

it('changes nothing when the confirmation is declined', function () {
    $guardian = User::factory()->guardian()->create();
    $hash = $guardian->password;

    $this->artisan('guardians:reset-passwords')
        ->expectsConfirmation('Reset password 1 wali murid (yang password-nya belum tersimpan)? Password lama tidak bisa dipakai lagi.', 'no')
        ->assertFailed();

    expect($guardian->refresh()->password)->toBe($hash);
});
