<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach ([
            'v2_subscription_risk_requests' => 'v2_subscription_gateway_requests',
            'v2_subscription_risk_events' => 'v2_subscription_gateway_events',
            'v2_subscription_risk_watchlist' => 'v2_subscription_gateway_watchlist',
            'v2_subscription_risk_banlist' => 'v2_subscription_gateway_banlist',
        ] as $legacy => $current) {
            if (Schema::hasTable($legacy) && !Schema::hasTable($current)) {
                Schema::rename($legacy, $current);
            }
        }
    }

    public function down(): void
    {
        foreach ([
            'v2_subscription_gateway_requests' => 'v2_subscription_risk_requests',
            'v2_subscription_gateway_events' => 'v2_subscription_risk_events',
            'v2_subscription_gateway_watchlist' => 'v2_subscription_risk_watchlist',
            'v2_subscription_gateway_banlist' => 'v2_subscription_risk_banlist',
        ] as $current => $legacy) {
            if (Schema::hasTable($current) && !Schema::hasTable($legacy)) {
                Schema::rename($current, $legacy);
            }
        }
    }
};
