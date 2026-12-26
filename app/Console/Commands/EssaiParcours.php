<?php

namespace App\Console\Commands;

use App\Http\Middleware\PreventRequestsDuringMaintenance;
use App\Support\DonneesEssai;
use App\Support\ParcoursEssai;
use App\Support\PasserelleEssai;
use App\Support\PasserellePaiement;
use Illuminate\Cache\RateLimiter as Limiteur;
use Illuminate\Console\Command;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Déroule automatiquement le parcours d'un promoteur (inscription, fiche, demandes, paiement) en passant par les vraies
 * pages de l'application, et affiche le résultat de chaque contrôle.
 *
 * Rien n'est conservé : les écritures en base sont faites dans une transaction annulée à la fin, les fichiers vont dans
 * un dossier temporaire supprimé à la fin, les sessions et le cache restent en mémoire. Aucun e-mail ne part et les
 * opérateurs de paiement ne sont pas appelés (réponses simulées). Refusé en production.
 */
class EssaiParcours extends Command
{
    protected $signature = 'essai:parcours';

    protected $description = 'Teste automatiquement le parcours promoteur, de l\'inscription au paiement (local, rien n\'est conservé)';

    public function handle()
    {
        if (app()->environment('production')) {
            $this->error('Refusé : le parcours d\'essai ne se lance pas en production.');
            return 1;
        }

        $debut = microtime(true);
        $stockageReel = storage_path('app/public/files');
        $dossier = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'essai-parcours-'.Str::lower(Str::random(12));
        $avant = $this->compterLignes();

        $parcours = new ParcoursEssai($this->laravel, $dossier, fn (string $etat, string $texte, ?string $detail) => $this->afficher($etat, $texte, $detail));

        DB::beginTransaction();
        try {
            $this->isoler($dossier, $parcours);
            $parcours->derouler();
        } finally {
            DB::rollBack(0);
            File::deleteDirectory($dossier);
        }

        return $this->bilan($parcours, $avant, $stockageReel, microtime(true) - $debut);
    }

    /** Pour la durée de la commande : fichiers, cache, sessions, journaux, e-mails et paiements hors de l'application réelle. */
    private function isoler(string $dossier, ParcoursEssai $parcours): void
    {
        File::makeDirectory($dossier.'/app/public/files', 0755, true);
        $this->laravel->useStoragePath($dossier);
        config([
            'filesystems.default' => 'local',
            'filesystems.disks.local.root' => $dossier.DIRECTORY_SEPARATOR.'app',
            'filesystems.disks.public.root' => $dossier.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'public',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'logging.default' => 'null',
            'mail.default' => 'array',
            'queue.default' => 'sync',
        ]);
        Storage::forgetDisk(['local', 'public']);

        // Limites de tentatives (connexion, envoi du code...) : comptées en mémoire, pas dans le cache réel
        $ancien = $this->laravel->make(Limiteur::class);
        $nouveau = new Limiteur(Cache::store('array'));
        foreach (['login', 'two-factor', 'api'] as $nom) {
            if ($limite = $ancien->limiter($nom)) {
                $nouveau->for($nom, $limite);
            }
        }
        RateLimiter::swap($nouveau);

        // Le parcours fonctionne même si le site local est en maintenance
        $this->laravel->instance(PreventRequestsDuringMaintenance::class, new class {
            public function handle($request, $suite)
            {
                return $suite($request);
            }
        });

        // E-mails : lus par le parcours (code de vérification), jamais envoyés
        Event::listen(MessageSending::class, function (MessageSending $evenement) use ($parcours) {
            $parcours->recevoirEmail($evenement->message);

            return false;
        });
        // Erreurs que l'application note dans son journal en affichant un message général : montrées avec l'échec
        Event::listen(MessageLogged::class, function (MessageLogged $evenement) use ($parcours) {
            if (in_array($evenement->level, ['error', 'critical', 'alert', 'emergency'], true)) {
                $parcours->noterErreur($evenement->message);
            }
        });

        $passerelle = new PasserelleEssai();
        $this->laravel->instance(PasserellePaiement::class, $passerelle);
        $parcours->utiliserPasserelle($passerelle);
    }

    private function afficher(string $etat, string $texte, ?string $detail): void
    {
        if ($etat === ParcoursEssai::TITRE) {
            $this->newLine();
            $this->line('<options=bold>'.$texte.'</>');
            return;
        }
        $etiquettes = [
            ParcoursEssai::REUSSI => '<info>  OK         </info>',
            ParcoursEssai::ECHEC => '<error>  ÉCHEC      </error>',
            ParcoursEssai::A_CORRIGER => '<comment>  À CORRIGER </comment>',
            ParcoursEssai::NON_FAIT => '<comment>  NON FAIT   </comment>',
        ];
        $this->line($etiquettes[$etat].' '.$texte);
        if ($detail !== null && $detail !== '') {
            $this->line('              → '.$detail);
        }
    }

    private function bilan(ParcoursEssai $parcours, array $avant, string $stockageReel, float $duree): int
    {
        // Contrôle que la base et les fichiers réels sont bien dans leur état de départ
        $restes = [];
        foreach ($this->compterLignes() as $table => $nombre) {
            if ($nombre !== $avant[$table]) {
                $restes[] = $table.' : '.$avant[$table].' ligne(s) avant, '.$nombre.' après';
            }
        }
        foreach ($parcours->usagersCrees() as $id) {
            if (File::isDirectory($stockageReel.DIRECTORY_SEPARATOR.$id)) {
                $restes[] = 'dossier de fichiers '.$id;
            }
        }

        $n = $parcours->totaux();
        $this->newLine();
        $this->line('<options=bold>Bilan</>');
        $this->line('  '.$n[ParcoursEssai::REUSSI].' contrôle(s) réussi(s), '.$n[ParcoursEssai::ECHEC].' échec(s), '
            .$n[ParcoursEssai::A_CORRIGER].' point(s) à corriger, '.$n[ParcoursEssai::NON_FAIT].' étape(s) non faite(s), en '.round($duree).' s.');
        if ($restes === []) {
            $this->line('  Tout a été annulé : aucune ligne en base, aucun fichier, aucun e-mail envoyé, aucun paiement.');
        } else {
            $this->error('  Différences constatées après l\'annulation (normal si quelqu\'un utilise l\'application en même temps) :');
            foreach ($restes as $reste) {
                $this->line('    - '.$reste);
            }
        }

        return $n[ParcoursEssai::ECHEC] || $n[ParcoursEssai::NON_FAIT] ? 1 : 0;
    }

    /** Nombre de lignes de toutes les tables de la base (statistiques de SQL Server, sans parcourir les tables). */
    private function compterLignes(): array
    {
        return collect(DB::select('SELECT t.name, SUM(p.rows) AS n FROM sys.tables t JOIN sys.partitions p ON p.object_id = t.object_id AND p.index_id IN (0, 1) GROUP BY t.name'))
            ->mapWithKeys(fn ($l) => [$l->name => (int) $l->n])->all();
    }
}
