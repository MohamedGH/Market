<?php

use App\Services\OnlineCheckoutService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('marche:about', function () {
    $this->info('Marché Connect API — Laravel 13');
})->purpose('Afficher les informations du projet');


Artisan::command('marche:checkout-refunds:recover {--limit=50}', function (OnlineCheckoutService $checkout): int {
    $limit = (int) $this->option('limit');
    if ($limit < 1 || $limit > 500) {
        $this->error('La limite doit être comprise entre 1 et 500.');

        return 1;
    }

    $result = $checkout->recoverStaleRefunds($limit);
    $this->table(
        ['Vérifiées', 'Réservées', 'Remboursées', 'Toujours en attente', 'À contrôler', 'Erreurs', 'Ignorées'],
        [[
            $result['checked'],
            $result['claimed'],
            $result['refunded'],
            $result['still_pending'],
            $result['requires_attention'],
            $result['errors'],
            $result['skipped'],
        ]],
    );

    return $result['errors'] > 0 ? 1 : 0;
})->purpose('Réconcilier les remboursements Stripe Checkout interrompus');

Schedule::command('marche:checkout-refunds:recover --limit=50')
    ->everyMinute()
    ->withoutOverlapping(10);
