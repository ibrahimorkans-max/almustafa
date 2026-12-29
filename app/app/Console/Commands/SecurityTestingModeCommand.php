<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Security\TestingMode;
use App\Domain\Shared\BusinessRuleViolation;
use Illuminate\Console\Command;

/** The same switch as Platform → Settings, for when nobody can sign in to reach it. Test computers only. */
class SecurityTestingModeCommand extends Command
{
    protected $signature = 'security:testing-mode {state=status : on, off or status}';

    protected $description = 'Stop the extra sign-in checks for testing (never on the live system)';

    public function handle(TestingMode $mode): int
    {
        $state = (string) $this->argument('state');
        if (! in_array($state, ['on', 'off', 'status'], true)) {
            $this->error('Use on, off or status.');

            return self::INVALID;
        }
        if ($state !== 'status') {
            try {
                $mode->switch($state === 'on');
            } catch (BusinessRuleViolation $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        $until = $mode->until();
        $this->info($until === null ? 'Testing mode is OFF: every sign-in check works.'
            : 'Testing mode is ON until '.$until->timezone('Asia/Karachi')->format('d M Y H:i').': the extra sign-in checks are stopped.');

        return self::SUCCESS;
    }
}
