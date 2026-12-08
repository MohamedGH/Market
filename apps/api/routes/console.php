<?php

use Illuminate\\Support\\Facades\\Artisan;

Artisan::command('marche:about', function () {
    $this->info('Marché Connect API — Laravel 13');
})->purpose('Afficher les informations du projet');
