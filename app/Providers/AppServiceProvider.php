<?php

namespace App\Providers;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Messages de dates lisibles en français : « avant aujourd'hui », « après le 01/01/1906 »,
        // ou le nom du champ comparé (« après la date de départ »).
        foreach (['before', 'after', 'before_or_equal', 'after_or_equal', 'date_equals'] as $regle) {
            Validator::replacer($regle, function ($message, $attribut, $r, $parametres, $validateur) {
                $p = (string) ($parametres[0] ?? '');
                $lisible = match (strtolower($p)) {
                    'today', 'now' => "aujourd'hui",
                    'tomorrow' => 'demain',
                    'yesterday' => 'hier',
                    default => null,
                };
                if ($lisible === null) {
                    $lisible = array_key_exists($p, $validateur->getData()) || ! strtotime($p)
                        ? $validateur->getDisplayableAttribute($p)
                        : date('d/m/Y', strtotime($p));
                }
                // « le » seulement devant une date chiffrée (« après le 24/12/1906 », « avant aujourd'hui »)
                return preg_match('#^\d{2}/\d{2}/\d{4}$#', $lisible)
                    ? str_replace(':date', $lisible, $message)
                    : str_replace(['le :date', ':date'], $lisible, $message);
            });
        }
    }
}
