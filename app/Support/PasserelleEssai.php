<?php

namespace App\Support;

/**
 * Remplace PasserellePaiement pendant « php artisan essai:parcours » : renvoie les réponses préparées par le parcours
 * et garde les requêtes reçues, sans jamais appeler Orange ni Moov.
 */
class PasserelleEssai extends PasserellePaiement
{
    private array $reponses = [];
    private array $requetes = [];

    /** Prochaine réponse d'Orange ; null : service injoignable. */
    public function preparerOrange(?string $statut, string $message = 'Réponse simulée'): void
    {
        $this->reponses[] = $statut === null
            ? ['reponse' => false, 'errno' => 7]
            : ['reponse' => '<COMMAND><status>'.$statut.'</status><message>'.$message.'</message><transID>ESSAI-OM</transID></COMMAND>', 'errno' => 0];
    }

    /** Prochaine réponse de Moov ; null : service injoignable. */
    public function preparerMoov(?string $statut, string $message = 'Réponse simulée'): void
    {
        $this->reponses[] = $statut === null
            ? ['reponse' => false, 'erreur' => 'Service injoignable (simulé)']
            : ['reponse' => json_encode(['request-id' => 'ESSAI-REQ', 'trans-id' => 'ESSAI-MOOV', 'status' => $statut, 'message' => $message]), 'erreur' => ''];
    }

    public function orange(string $xml): array
    {
        return $this->repondre(['operateur' => 'orange', 'xml' => $xml]);
    }

    public function moov(array $donnees, string $commande): array
    {
        return $this->repondre(['operateur' => 'moov', 'donnees' => $donnees, 'commande' => $commande]);
    }

    /** Dernière requête reçue depuis le dernier appel, ou null si aucune. */
    public function derniereRequete(): ?array
    {
        $derniere = end($this->requetes) ?: null;
        $this->requetes = [];

        return $derniere;
    }

    public function oublierReponses(): void
    {
        $this->reponses = [];
        $this->requetes = [];
    }

    private function repondre(array $requete): array
    {
        $this->requetes[] = $requete;
        if ($this->reponses === []) {
            throw new \RuntimeException('Appel de paiement non prévu par le parcours d\'essai ('.$requete['operateur'].').');
        }

        return array_shift($this->reponses);
    }
}
