<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

#[Signature('guardians:reset-passwords
    {--all : Reset semua wali murid, bukan hanya yang password-nya belum tersimpan}
    {--password= : Pakai satu password yang sama untuk semua wali (default: acak per wali)}
    {--force : Jalankan tanpa konfirmasi}')]
#[Description('Bulk reset password akun wali murid agar password-nya bisa dilihat admin')]
class ResetGuardianPasswords extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $fixedPassword = $this->option('password');

        if ($fixedPassword !== null) {
            $validator = Validator::make(['password' => $fixedPassword], ['password' => ['required', 'string', Password::default()]]);

            if ($validator->fails()) {
                $this->components->error($validator->errors()->first('password'));

                return self::FAILURE;
            }
        }

        $guardians = User::query()
            ->where('role', Role::Guardian)
            ->unless($this->option('all'), fn ($query) => $query->whereNull('plain_password'))
            ->orderBy('name')
            ->get();

        if ($guardians->isEmpty()) {
            $this->components->info('Tidak ada wali murid yang perlu di-reset.');

            return self::SUCCESS;
        }

        $scope = $this->option('all') ? 'SEMUA' : 'yang password-nya belum tersimpan';

        if (! $this->option('force') && ! $this->confirm("Reset password {$guardians->count()} wali murid ({$scope})? Password lama tidak bisa dipakai lagi.")) {
            $this->components->warn('Dibatalkan.');

            return self::FAILURE;
        }

        $rows = DB::transaction(fn () => $guardians->map(function (User $guardian) use ($fixedPassword): array {
            $password = $fixedPassword ?? User::generateGuardianPassword();

            $guardian->setPassword($password)->save();

            return [$guardian->name, (string) $guardian->phone, $password];
        })->all());

        ActivityLog::record('guardian.passwords_reset', 'Reset massal password '.count($rows).' akun wali murid lewat command', properties: [
            'count' => count($rows),
            'all' => (bool) $this->option('all'),
            'same_password' => $fixedPassword !== null,
        ]);

        $this->table(['Nama', 'No. HP', 'Password baru'], $rows);
        $this->components->info(count($rows).' password wali murid di-reset. Password juga bisa dilihat di halaman Wali Murid.');

        return self::SUCCESS;
    }
}
