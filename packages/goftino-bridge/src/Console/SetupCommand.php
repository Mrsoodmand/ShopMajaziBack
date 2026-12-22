<?php

namespace GoftinoBridge\Console;

use GoftinoBridge\BridgeException;
use GoftinoBridge\Clients\GoftinoClient;
use GoftinoBridge\Connector;
use GoftinoBridge\Settings;
use GoftinoBridge\Webhooks;
use Illuminate\Console\Command;

class SetupCommand extends Command
{
    protected $signature = 'goftino:setup
        {--check : Only test the connections, change nothing}
        {--bot= : Only this bot (telegram or bale)}
        {--force : Take over a bot that is already connected to another address}';
    protected $description = 'Connect the Telegram and Bale bots to Goftino';

    public function handle(Settings $settings, Connector $connector, GoftinoClient $goftino): int
    {
        $ok = true;
        if (!str_starts_with(Webhooks::url(''), 'https://')) {
            $this->error('GOFTINO_BRIDGE_URL (or APP_URL) must start with https://');
            return self::FAILURE;
        }

        $settings->ensureSecret();

        try {
            $panel = $goftino->panel();
            $this->info("Goftino: connected, {$panel['plan_remain_chats']} chats and {$panel['plan_remain_days']} days left");
        } catch (BridgeException $e) {
            $this->error($e->getMessage());
            $ok = false;
        }

        foreach ($this->option('bot') ? [$this->option('bot')] : Settings::PLATFORMS as $platform) {
            $token = $settings->token($platform);
            if (!$token) {
                $this->warn("$platform: no token, skipped");
                continue;
            }
            try {
                ['username' => $username, 'takenBy' => $takenBy] = $connector->look($platform, $token);
                $this->info("$platform: @$username");
                if ($takenBy && !$this->option('force')) {
                    $this->error("$platform: already connected to $takenBy. Connecting it here cuts that off; use --force to do it.");
                    $ok = false;
                } elseif ($this->option('check')) {
                    $this->line($settings->connected($platform) ? '  connected to this site' : '  not connected to this site yet');
                } else {
                    $connector->connect($platform, $token, $username);
                    $this->info('  connected to this site');
                }
            } catch (BridgeException $e) {
                $this->error($e->getMessage());
                $ok = false;
            }
        }

        $this->newLine();
        $this->line('Webhook address for Goftino (تنظیمات › API). Keep it private:');
        $this->line(Webhooks::goftinoUrl());
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
