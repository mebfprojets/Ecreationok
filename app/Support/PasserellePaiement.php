<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Envoi des requêtes de paiement à Orange Money et Moov Money.
 *
 * Uniquement le transport : la requête est préparée et la réponse interprétée dans DemandeController. Isolé ici pour
 * que « php artisan essai:parcours » puisse le remplacer par des réponses simulées, sans appeler les opérateurs.
 */
class PasserellePaiement
{
    /**
     * Orange Money : envoi de la commande XML.
     *
     * @return array{reponse: string|bool, errno: int} errno différent de 0 : service injoignable ou réponse HTTP en erreur
     */
    public function orange(string $xml): array
    {
        set_time_limit(120);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'https://apiom.orange.bf/');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_USERAGENT, $_SERVER['HTTP_USER_AGENT']);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FAILONERROR, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/xml',
            'Content-Length: '.strlen($xml),
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $xml);

        $reponse = curl_exec($ch);
        $errno = curl_errno($ch);
        if ($errno) {
            Log::error('Paiement Orange, service injoignable : cURL '.$errno.' '.curl_error($ch));
        }
        curl_close($ch);

        return ['reponse' => $reponse, 'errno' => $errno];
    }

    /**
     * Moov Money : $commande vaut « process-create-mror-otp » (envoi du code au client)
     * ou « process-commit-otppay » (confirmation avec le code).
     *
     * @return array{reponse: string|bool, erreur: string} erreur non vide : service injoignable
     */
    public function moov(array $donnees, string $commande): array
    {
        $acces = base64_encode(config('services.moov.utilisateur').':'.config('services.moov.mot_de_passe'));
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => config('services.moov.url'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING       => 'UTF-8',
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => json_encode($donnees),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic '.$acces,
                'Content-Type: application/json',
                'Accept: */*',
                'command-id: '.$commande,
            ],
        ]);

        $reponse = curl_exec($ch);
        $erreur = curl_error($ch);
        if ($erreur) {
            Log::error('Paiement Moov ('.$commande.'), service injoignable : cURL '.curl_errno($ch).' '.$erreur);
        } else {
            $refus = self::refusMoov($reponse, (int) curl_getinfo($ch, CURLINFO_HTTP_CODE));
            if ($refus !== null) {
                Log::error('Paiement Moov ('.$commande.'), '.$refus);
            }
        }
        curl_close($ch);

        return ['reponse' => $reponse, 'erreur' => $erreur];
    }

    /**
     * Raison du refus à écrire dans le log, ou null si Moov a accepté (statut 0). Le client ne voit qu'un message
     * général : sans cette trace, rien n'indique pourquoi Moov a refusé. Les numéros de téléphone sont masqués.
     */
    public static function refusMoov($reponse, int $codeHttp): ?string
    {
        $donnees = json_decode((string) $reponse, true);
        if (!is_array($donnees) || !isset($donnees['status'])) {
            return 'réponse inattendue : HTTP '.$codeHttp.', '.strlen((string) $reponse).' octets, sans statut';
        }
        if ((string) $donnees['status'] === '0') {
            return null;
        }
        $message = $donnees['message'] ?? '';
        $message = is_string($message) ? $message : json_encode($message);

        return 'refusé par Moov : HTTP '.$codeHttp.', statut '.json_encode($donnees['status']).', message : '
            .mb_substr(preg_replace('/\d{8,}/', '********', $message), 0, 300);
    }
}
