<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // onOneServer : avec plusieurs serveurs API (planificateur lancé sur plusieurs
        // machines par erreur), chaque tâche ne tourne qu'une fois par échéance
        // (verrou dans le cache Redis partagé). Sans effet sur un seul serveur.
        // withoutOverlapping : si une exécution dépasse la minute (forte charge),
        // la suivante est sautée au lieu de tourner en parallèle.

        // Nettoyer les locks toutes les minutes
        $schedule->command('sieges:nettoyer-locks')->everyMinute()->withoutOverlapping()->onOneServer();

        // Libérer les réservations dont le délai de paiement est dépassé
        // (anciennement exécuté à chaque GET plan de sièges / dashboard client)
        $schedule->command('reservations:liberer-expirees')->everyMinute()->withoutOverlapping()->onOneServer();

        // Paiements clients pas encore vérifiés par la compagnie : relance à 5 min, 10 min, puis toutes les 15 min
        $schedule->command('paiements:relancer-verifications')->everyMinute()->withoutOverlapping()->onOneServer();

        // Passerelle mobile money : état des paiements en attente, reversements aux compagnies
        $schedule->command('paiements:suivre-passerelle')->everyMinute()->withoutOverlapping()->onOneServer();

        // Remboursements (voyage annulé par la compagnie) : à faire (compagnie), à confirmer (client) — 09:00
        $schedule->command('remboursements:relancer')->dailyAt('09:00')->onOneServer();

        // Publication automatique des voyages planifiés (non publiés) dont la date de publication est atteinte
        $schedule->command('voyages:publier')->everyMinute()->withoutOverlapping()->onOneServer();

        // Gestion automatique des statuts de voyages (chaque minute : remplace
        // aussi autoCompleterVoyages(), anciennement exécuté à chaque GET admin)
        $schedule->command('voyages:gestion-statuts')->everyMinute()->withoutOverlapping()->onOneServer();

        // Suivi des voitures en route : départ automatique si l'embarquement n'est pas
        // clôturé 1 h après l'heure de départ, alertes de retard
        $schedule->command('voyages:suivi')->everyMinute()->withoutOverlapping()->onOneServer();

        // Rappels de voyage : J-2, J-1, J-0 (dédup par jour) + avertissement clients 8h avant
        // (toutes les heures pour couvrir les voyages partant à n'importe quelle heure)
        $schedule->command('voyages:rappels')->hourly()->onOneServer();

        // Commission FANDRIO : tranche à verser dès N voyages terminés (ou 30 jours) — toutes les 15 min
        $schedule->command('commissions:generer-collectes')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

        // Commission non versée : rappel quotidien, avertissement à 7 j, suspension après 14 j (08:00)
        $schedule->command('commissions:suspendre-impayees')->dailyAt('08:00')->onOneServer();

        // Versements aux chauffeurs : figer les voyages passés et rappeler les non réglés (08:00)
        $schedule->command('versements:rappels')->dailyAt('08:00')->onOneServer();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
