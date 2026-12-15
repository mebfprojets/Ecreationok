<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Support\Facades\Auth;
use App\Models\Usager;
use App\Models\Demande;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;
    public const REGLE_FICHIER = 'file|mimes:pdf,jpg,jpeg,png|max:10240'; // 10 Mo, comme le contrôle du navigateur

    /** Code d'organisation du siège : ses agents voient les demandes de tous les CEFORE. */
    public const ORGANISATION_SIEGE = '001000';

    protected function estAgent($user): bool
    {
        return $user && $user->isadmin != null;
    }

    protected function estAgentSiege($user): bool
    {
        return $this->estAgent($user) && (string) $user->organisation === self::ORGANISATION_SIEGE;
    }

    /**
     * Promoteur : uniquement ses propres données.
     * Agent : uniquement les promoteurs ayant une demande dans son CEFORE (le siège voit tout).
     */
    protected function autoriserUsager($usagerId): void
    {
        $user = Auth::user();

        if (!$user || $usagerId === null) {
            abort(403);
        }
        if ($this->estAgent($user)) {
            if ($this->estAgentSiege($user)
                || Demande::where('usager_id', $usagerId)->where('organisation_code', $user->organisation)->exists()) {
                return;
            }
            abort(403);
        }

        $usager = Usager::where('user_id', $user->id)->first();

        if (!$usager || (int) $usagerId !== (int) $usager->id) {
            abort(403);
        }
    }

    /** Promoteur : sa propre demande. Agent : une demande de son CEFORE (le siège voit tout). */
    protected function autoriserDemande(?Demande $demande): void
    {
        if (!$demande) {
            abort(404);
        }
        if ($this->estAgent(Auth::user())) {
            $this->autoriserAgentDemande($demande);
            return;
        }
        $this->autoriserUsager($demande->usager_id);
    }

    /** Pages de l'espace agents : la demande doit relever du CEFORE de l'agent (le siège voit tout). */
    protected function autoriserAgentDemande(?Demande $demande): void
    {
        if (!$demande) {
            abort(404);
        }
        $user = Auth::user();
        if (!$this->estAgent($user)) {
            abort(403);
        }
        if (!$this->estAgentSiege($user) && (string) $demande->organisation_code !== (string) $user->organisation) {
            abort(403, 'Cette demande relève d’un autre CEFORE.');
        }
    }

    /**
     * Période choisie sur une liste ou le tableau de bord (?du=AAAA-MM-JJ&au=AAAA-MM-JJ, bornes incluses ; sans date : toute la période).
     * Une date invalide est ignorée et signalée, plutôt que de renvoyer vers la page (ce qui bouclerait sur un lien erroné).
     */
    protected function periodeTableau(\Illuminate\Http\Request $request): array
    {
        $lire = function ($valeur) {
            $date = is_string($valeur) ? \DateTime::createFromFormat('!Y-m-d', $valeur) : false;
            return $date && $date->format('Y-m-d') === $valeur ? $valeur : null;
        };
        $du = $lire($request->query('du'));
        $au = $lire($request->query('au'));
        $erreur = ($request->filled('du') && !$du) || ($request->filled('au') && !$au)
            ? 'Une date de la période n’est pas valide : elle a été ignorée.' : null;
        if ($du && $au && $du > $au) {
            [$du, $au] = [$au, $du];
        }
        $format = fn ($date) => \Carbon\Carbon::parse($date)->format('d/m/Y');
        $libelle = $du && $au ? ($du === $au ? 'Le '.$format($du) : 'Du '.$format($du).' au '.$format($au))
            : ($du ? 'Depuis le '.$format($du) : ($au ? 'Jusqu’au '.$format($au) : 'Toute la période'));

        return ['du' => $du, 'au' => $au, 'active' => $du || $au, 'libelle' => $libelle, 'erreur' => $erreur];
    }

    /** Limite une requête à la période (format ISO avec « T » : interprété de la même façon quelle que soit la langue de SQL Server). */
    protected function dansPeriode($requete, ?array $periode, string $colonne = 'created_at')
    {
        return $requete
            ->when($periode['du'] ?? null, fn ($q, $du) => $q->where($colonne, '>=', $du.'T00:00:00'))
            ->when($periode['au'] ?? null, fn ($q, $au) => $q->where($colonne, '<', \Carbon\Carbon::parse($au)->addDay()->format('Y-m-d').'T00:00:00'));
    }

    /**
     * Paramètres envoyés par un tableau DataTables chargé page par page (serverSide) :
     * début, nombre de lignes (100 au plus), motif LIKE de la recherche (échappé pour SQL Server) ou null, colonne et sens du tri.
     */
    protected function parametresTableau(\Illuminate\Http\Request $request, array $colonnesTriables, string $triParDefaut): array
    {
        $recherche = trim((string) data_get($request->input('search'), 'value', ''));

        return [
            'debut' => max(0, (int) $request->input('start', 0)),
            'longueur' => max(1, min(100, (int) $request->input('length', 25))),
            'motif' => $recherche === '' ? null : '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $recherche).'%',
            'tri' => $colonnesTriables[(int) data_get($request->input('order'), '0.column', -1)] ?? $triParDefaut,
            'sens' => data_get($request->input('order'), '0.dir') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /** Demandes de plusieurs promoteurs, les plus récentes d'abord, groupées par promoteur (une seule requête par page de tableau). */
    protected function demandesParUsager($usagerIds)
    {
        return Demande::whereIn('usager_id', $usagerIds)
            ->orderBy('created_at', 'desc')
            ->get(['id', 'usager_id', 'organisation_code', 'commercial_name', 'denomination_social', 'etat', 'paye', 'created_at'])
            ->groupBy('usager_id');
    }

    /**
     * Colonne « Dernière demande » des listes « Comptes » et « Promoteurs » : lien vers la dernière demande que l'agent connecté
     * peut ouvrir (même règle que autoriserAgentDemande). Celles d'un autre CEFORE sont signalées, sans nom ni lien.
     */
    protected function derniereDemandeHtml($demandes): string
    {
        $agent = Auth::user();
        $siege = $this->estAgentSiege($agent);
        $derniere = $demandes->first(fn ($d) => $siege || (string) $d->organisation_code === (string) $agent->organisation);
        if (!$derniere) {
            return '<span class="text-muted">'.($demandes->isEmpty() ? 'Aucune demande' : 'Dans un autre CEFORE').'</span>';
        }
        [$libelle, $couleur] = (int) $derniere->paye !== 1 ? ['Non payée', 'secondary']
            : ([1 => ['Validée', 'success'], 2 => ['Rejetée', 'danger']][(int) $derniere->etat] ?? ['À valider', 'warning']);
        $nom = trim((string) $derniere->commercial_name) ?: (trim((string) $derniere->denomination_social) ?: 'Demande sans nom');

        return '<a href="'.e(route('detail.demande', $derniere->id)).'" class="fw-semibold text-decoration-none">'.e($nom).'</a>'
            .' <span class="badge text-bg-'.$couleur.'">'.$libelle.'</span>'
            .'<div class="small text-muted">du '.($derniere->created_at ? \Carbon\Carbon::parse($derniere->created_at)->format('d/m/Y') : '—').'</div>';
    }

    /** Refus standard de l'espace agents (message flash puis retour à la page précédente). */
    protected function refuserAcces()
    {
        flash("Vous n'avez pas le droit d'accéder à cette ressource. Veuillez contacter l'administrateur.")->error();

        return redirect()->back();
    }

    /** Messages en français pour la règle REGLE_FICHIER (la langue de l'application est l'anglais). */
    protected function messagesFichier(string ...$champs): array
    {
        $messages = [];
        foreach ($champs as $champ) {
            $messages[$champ.'.required'] = 'Veuillez sélectionner le fichier à envoyer.';
            $messages[$champ.'.file'] = 'Le fichier n’a pas été reçu correctement. Sélectionnez-le de nouveau.';
            $messages[$champ.'.uploaded'] = 'Le fichier n’a pas pu être envoyé : il est probablement trop volumineux.';
            $messages[$champ.'.mimes'] = 'Le fichier doit être au format PDF, JPG ou PNG.';
            $messages[$champ.'.max'] = 'Le fichier ne doit pas dépasser 10 Mo.';
        }

        return $messages;
    }
}
