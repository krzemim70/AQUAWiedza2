<?php

namespace App\Console\Commands;

use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Aquarium\Actions\CreateTank;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\ActivateAccount;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Models\User;
use Illuminate\Console\Command;

class SeedMobileTest extends Command
{
    protected $signature = 'mobile:seed-test {account-file : Plik z polami email i password}';

    protected $description = 'Przygotowuje lokalne dane do testów aplikacji.';

    public function handle(): int
    {
        if (! app()->isLocal()) {
            $this->error('Polecenie działa wyłącznie w środowisku local.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('account-file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('Nie można odczytać pliku konta.');

            return self::FAILURE;
        }

        $fields = parse_ini_file($path, false, INI_SCANNER_RAW);
        if (! is_array($fields) || ! filter_var($fields['email'] ?? null, FILTER_VALIDATE_EMAIL) || empty($fields['password'])) {
            $this->error('Plik konta musi zawierać email i password.');

            return self::FAILURE;
        }

        if (User::where('email', $fields['email'])->exists()) {
            $this->error('Konto już istnieje. Nie zmieniono jego danych.');

            return self::FAILURE;
        }

        if ($this->call('kb:import', ['path' => base_path('tests/Fixtures/KnowledgeBase')]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        config(['app.dev_test_password' => $fields['password']]);
        if ($this->call('shops:seed-test') !== self::SUCCESS) {
            return self::FAILURE;
        }

        $user = User::create(['name' => 'Konto testowe', 'email' => $fields['email'], 'password' => $fields['password'], 'type' => AccountType::Aquarist]);
        app(ActivateAccount::class)->handle($user);
        app(AcceptConsents::class)->handle($user, false, null);
        if (! Tank::ownedBy($user)->exists()) {
            app(CreateTank::class)->handle($user, new TankData('Zbiornik testowy', TankType::General->value, TankBand::Medium->value));
        }

        $this->info('Przygotowano konto i zbiornik testowy.');

        return self::SUCCESS;
    }
}
