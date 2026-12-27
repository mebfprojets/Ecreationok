<?php

namespace App\Support;

use App\Exceptions\EtapeInterrompueException;
use App\Exceptions\TransactionPerdueException;
use App\Models\Demande;
use App\Models\Paiement;
use App\Models\PieceJointe;
use App\Models\Usager;
use App\Models\User;
use App\Models\UsagerConjoint;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Étapes de « php artisan essai:parcours ». Chaque action est une vraie requête envoyée à l'application (routes, session,
 * jeton CSRF, contrôles de saisie), comme le ferait le navigateur d'un promoteur ; le résultat est vérifié en base.
 * L'isolement (transaction annulée, dossier temporaire, e-mails et paiements simulés) est fait par EssaiParcours.
 */
class ParcoursEssai
{
    public const TITRE = 'titre';
    public const REUSSI = 'reussi';
    public const ECHEC = 'echec';
    public const A_CORRIGER = 'a_corriger';   // faiblesse connue de l'application : signalée, sans faire échouer le parcours
    public const NON_FAIT = 'non_fait';

    /** Domaine réel exigé par le contrôle DNS de l'inscription ; aucun e-mail n'y est envoyé (voir EssaiParcours). */
    private const DOMAINE_EMAIL = 'me.bf';

    /** Image PNG de 1 x 1 pixel : signature et photo d'identité. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Application $app;
    private string $dossier;
    private Closure $afficher;
    private PasserelleEssai $passerelle;

    private array $cookies = [];
    private array $emails = [];
    private array $erreurs = [];
    private array $totaux = [self::REUSSI => 0, self::ECHEC => 0, self::A_CORRIGER => 0, self::NON_FAIT => 0];
    private array $usagers = [];

    private string $suffixe;
    private string $email;
    private string $motDePasse;
    private ?Usager $promoteur = null;
    private ?Usager $conjoint = null;
    private ?Demande $individuelle = null;
    private ?Demande $societe = null;

    public function __construct(Application $app, string $dossier, Closure $afficher)
    {
        $this->app = $app;
        $this->dossier = $dossier;
        $this->afficher = $afficher;
        $this->suffixe = Str::upper(Str::random(8));
        $this->email = 'essai.parcours.'.Str::lower($this->suffixe).'@'.self::DOMAINE_EMAIL;
        $this->motDePasse = Str::random(14);
    }

    public function utiliserPasserelle(PasserelleEssai $passerelle): void
    {
        $this->passerelle = $passerelle;
    }

    public function recevoirEmail(object $message): void
    {
        $this->emails[] = ['a' => array_keys((array) $message->getTo()), 'objet' => (string) $message->getSubject()];
    }

    public function noterErreur(string $message): void
    {
        $this->erreurs[] = $message;
    }

    public function totaux(): array
    {
        return $this->totaux;
    }

    public function usagersCrees(): array
    {
        return $this->usagers;
    }

    public function derouler(): void
    {
        $compte = $this->etape('1. Compte', fn () => $this->etapeCompte());
        $fiche = $this->etape('2. Fiche du promoteur', fn () => $this->etapeFiche(), $compte);
        $this->etape('3. Entreprise individuelle', fn () => $this->etapeIndividuelle(), $fiche);
        $this->etape('4. Société', fn () => $this->etapeSociete(), $fiche);
        $this->etape('5. IFU non facturé (BAZEGA et GANZOURGOU)', fn () => $this->etapeIfu(), $fiche);
        $this->etape('6. Paiement Orange Money (réponses simulées)', fn () => $this->etapeOrange(), (bool) $this->individuelle);
        $this->etape('6. Paiement Moov Money (réponses simulées)', fn () => $this->etapeMoov(), (bool) $this->societe);
    }

    // ------------------------------------------------------------------ 1. Compte

    private function etapeCompte(): void
    {
        $this->exiger('La page d\'accueil s\'affiche', $this->get('/')->getStatusCode() === 200);

        $reponse = $this->post('/inscription/code', ['email' => $this->email], [], true);
        $this->exiger('Un code de vérification est envoyé à l\'adresse saisie', $reponse->getStatusCode() === 200 && count($this->emails) === 1,
            $this->raison($reponse).' (ce contrôle a besoin d\'Internet : l\'existence du domaine de l\'adresse est vérifiée)');
        $email = end($this->emails);
        $this->exiger('L\'e-mail contient un code à 6 chiffres', $email['a'] === [$this->email] && preg_match('/\b(\d{6})\b/', $email['objet'], $m) === 1);
        $code = $m[1];

        $inscription = ['name' => DonneesEssai::PREFIXE.' PARCOURS', 'email' => $this->email, 'password' => $this->motDePasse,
            'password_confirmation' => $this->motDePasse, 'terms' => 'on'];
        $this->post('/register', $inscription + ['code_verification' => $code === '000000' ? '000001' : '000000']);
        $this->verifier('Un code faux est refusé, aucun compte n\'est créé',
            $this->erreurSaisie('code_verification') !== null && !User::where('email', $this->email)->exists());

        $reponse = $this->post('/register', $inscription + ['code_verification' => $code]);
        $compte = User::where('email', $this->email)->first();
        $this->exiger('Le bon code crée le compte, déjà vérifié', $compte && $compte->email_verified_at !== null, $this->raison($reponse));
        $this->verifier('Le mot de passe est enregistré chiffré', $compte->password !== $this->motDePasse && Hash::check($this->motDePasse, $compte->password));
        $this->verifier('Le nouveau compte n\'est pas un compte agent', $compte->isadmin === null);
        $this->verifier('Le promoteur est connecté après l\'inscription', $this->estConnecte());

        $this->post('/logout');
        $this->verifier('La déconnexion fonctionne', !$this->estConnecte());

        $envoyes = count($this->emails);
        $reponse = $this->post('/inscription/code', ['email' => $this->email], [], true);
        $this->verifier('Une adresse déjà inscrite ne peut pas demander un nouveau code', $this->refusChamp($reponse, 'email') && count($this->emails) === $envoyes);

        $this->post('/login', ['email' => $this->email, 'password' => 'faux-'.$this->motDePasse]);
        $this->verifier('Un mauvais mot de passe est refusé', !$this->estConnecte());
        $reponse = $this->post('/login', ['email' => $this->email, 'password' => $this->motDePasse]);
        $this->exiger('Le bon mot de passe connecte le promoteur', $this->estConnecte(), $this->raison($reponse));
        $this->verifier('Un promoteur n\'accède pas à l\'espace agents', $this->get('/backend/liste')->getStatusCode() !== 200);
    }

    // ------------------------------------------------------------------ 2. Fiche

    private function etapeFiche(): void
    {
        $this->exiger('Le formulaire du promoteur s\'affiche', $this->get('/create/usager')->getStatusCode() === 200);
        $lieu = $this->lieu(DB::table('provinces')->where('name', 'KADIOGO')->value('id'));

        // Conjoint créé depuis la fenêtre (appel AJAX), avec un passeport
        $personne = [
            'nom_usager' => DonneesEssai::PREFIXE.' CONJOINT', 'prenom_usager' => 'PARCOURS', 'genre_usager' => '1',
            'date_de_naissance' => '01-01-1992', 'lieu_de_naissance' => 'OUAGADOUGOU',
            'civilite' => $this->civilite('DOCTEUR'), 'type_piece_identite' => 'passeport',
            'nationalite_usager' => $this->nationalite(), 'pays_usager' => 'BF', 'adresse' => 'ADRESSE D\'ESSAI', 'telephone_mobile1' => '00000000',
        ];
        $passeport = 'ESS'.random_int(10000, 99999);
        foreach (['trop court (5 caractères)' => 'AB123', 'trop long (13 caractères)' => 'ABCD123456789', 'avec un tiret' => 'AB-12345'] as $cas => $numero) {
            $reponse = $this->post('/usager-storing', ['numero_piece' => $numero] + $personne, [], true);
            $this->verifier('Passeport '.$cas.' : refusé', $this->refusChamp($reponse, 'numero_piece'), $this->raison($reponse));
        }
        $reponse = $this->post('/usager-storing', ['numero_piece' => ' '.Str::lower($passeport).' '] + $personne, [], true);
        $this->conjoint = Usager::where('CIN', $passeport)->first();
        $this->exiger('Conjoint enregistré avec un passeport de 8 caractères', $reponse->getStatusCode() === 200 && $this->conjoint, $this->raison($reponse));
        $this->usagers[] = $this->conjoint->id;
        $this->verifier('Conjointe « Docteur » : le genre choisi (féminin) est respecté', (string) $this->conjoint->Gender === '1');
        $reponse = $this->post('/usager-storing', ['numero_piece' => $passeport] + $personne, [], true);
        $this->verifier('Le même numéro de pièce une deuxième fois : refusé', $this->refusChamp($reponse, 'numero_piece'));

        // Fiche du promoteur : homme marié
        $cnib = $this->nipLibre();
        $fiche = [
            'nom_usager' => DonneesEssai::PREFIXE, 'prenom_usager' => 'PARCOURS', 'civilite' => $this->civilite('MONSIEUR'),
            'date_de_naissance' => '01-01-1990', 'lieu_de_naissance' => 'OUAGADOUGOU', 'profession' => '110', 'type_piece_identite' => 'cnib',
            'situation_matrimoniale' => '2', 'conjoints' => [$this->conjoint->id], 'regime_matrimonial' => '4', 'date_mariage' => '20-06-2015', 'lieu_mariage' => 'OUAGADOUGOU',
            'nationalite_usager' => $this->nationalite(), 'pays_usager' => 'BF', 'region_usager' => $lieu->region, 'province_usager' => $lieu->province,
            'commune_usager' => $lieu->commune, 'arrondissement_usager' => $lieu->arrondissement, 'secteur_usager' => $lieu->secteur, 'telephone_mobile1' => '00000000', 'email_usager' => $this->email, 'adresse' => 'ADRESSE D\'ESSAI',
        ];
        foreach (['de 16 chiffres' => substr($cnib, 0, 16), 'avec une lettre' => 'B'.substr($cnib, 1)] as $cas => $numero) {
            $reponse = $this->post('/usager-storing', ['numero_piece' => $numero] + $fiche);
            $this->verifier('CNIB '.$cas.' : refusée', $this->erreurSaisie('numero_piece') !== null, $this->raison($reponse));
        }
        $reponse = $this->post('/usager-storing', ['numero_piece' => $cnib] + $fiche, ['piece_jointe_m' => $this->pdf('acte.pdf')]);
        $this->promoteur = Usager::where('CIN', $cnib)->first();
        $this->exiger('Fiche enregistrée avec une CNIB de 17 chiffres', (bool) $this->promoteur, $this->raison($reponse));
        $this->usagers[] = $this->promoteur->id;
        $this->verifier('La fiche est rattachée au compte du promoteur', (string) $this->promoteur->user_id === (string) User::where('email', $this->email)->value('id'));
        $this->verifier('Promoteur « Monsieur » : enregistré au masculin', (string) $this->promoteur->Gender === '2');
        $lien = UsagerConjoint::where('usager_id', $this->promoteur->id)->first();
        $this->verifier('Le conjoint est rattaché au promoteur, avec le mariage', $lien && (string) $lien->conjoint_id === (string) $this->conjoint->id && $lien->lieu_mariage === 'OUAGADOUGOU');
        $this->verifier('Le conjoint est enregistré « marié » lui aussi', (string) $this->conjoint->fresh()->SituationMatrimoniale === '2');
        $this->verifier('L\'acte de mariage est enregistré', PieceJointe::where('usager_id', $this->promoteur->id)->where('type_piece', 'acte_mariage')->exists());
    }

    // ------------------------------------------------------------------ 3. Entreprise individuelle

    private function etapeIndividuelle(): void
    {
        $lieu = $this->lieu(DB::table('provinces')->where('name', 'KADIOGO')->value('id'));
        $this->verifier('Le choix du type d\'entreprise s\'affiche', $this->get('/type/entreprise')->getStatusCode() === 200);
        $this->deposerPieces('ei');
        $reponse = $this->get('/create/demande');
        $this->verifier('Le formulaire de demande s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));

        $nom = $this->nomEntreprise('EI');
        $donnees = $this->saisieDemande('P1', $nom, $lieu);
        $this->post('/store/demande', ['signed' => ''] + $donnees);
        $this->verifier('Sans signature : la demande est refusée', $this->erreurSaisie('signed') !== null && !Demande::where('commercial_name', $nom)->exists());
        $this->post('/store/demande', ['signed' => base64_encode('<?php echo 1;')] + $donnees);
        $this->verifier('Signature qui n\'est pas une image : la demande est refusée', $this->flash('error') !== null && !Demande::where('commercial_name', $nom)->exists());
        $this->post('/store/demande', ['superficie' => '100,5'] + $donnees);
        $this->verifier('Superficie avec une virgule : la demande est refusée', $this->erreurSaisie('superficie') !== null && !Demande::where('commercial_name', $nom)->exists());

        $reponse = $this->post('/store/demande', $donnees);
        $demande = Demande::where('commercial_name', $nom)->first();
        $this->exiger('La demande est enregistrée', $reponse->getStatusCode() === 200 && $demande, $this->raison($reponse));
        $this->individuelle = $demande;
        $tarif = $this->tarif('P1', 1);
        $this->verifier('Montant à payer : '.$this->francs($tarif->montant_total).' (CPC toujours compris)',
            (int) $demande->montant_total === (int) $tarif->montant_total && (int) $demande->avecCPC === 1, 'enregistré : '.$this->francs($demande->montant_total));
        $this->verifier('Ce montant est affiché sur la page de paiement', str_contains($reponse->getContent(), $demande->montant_total.' FCFA'));
        $cefore = DB::table('organisations')->where('CodeRegion', $lieu->region)->value('CodeOrganisation');
        $this->verifier('La demande est rattachée au CEFORE de la région ('.$cefore.')', $demande->organisation_code === $cefore, 'enregistré : '.$demande->organisation_code);
        $this->verifier('Les 6 pièces et la signature sont rattachées à la demande', $this->piecesRattachees($demande, 'ei'));
        $this->verifierSignature($demande);

        $reponse = $this->get('/detail/demande/'.$demande->id);
        $this->verifier('Le détail de la demande s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));
        $reponse = $this->get('/show/demande');
        $this->verifier('La demande figure dans « Mes demandes »', $reponse->getStatusCode() === 200 && str_contains($reponse->getContent(), $nom), $this->raison($reponse));

        $this->post('/store/demande', $donnees);
        $this->verifier('Le même nom commercial une deuxième fois : refusé', Demande::where('commercial_name', $nom)->count() === 1 && $this->flash('error') !== null);
    }

    // ------------------------------------------------------------------ 4. Société

    private function etapeSociete(): void
    {
        $lieu = $this->lieu(DB::table('provinces')->where('name', 'KADIOGO')->value('id'));
        $this->deposerPieces('es');
        $fonction = DB::table('valeurs')->where('parametre_id', 8)->orderBy('id')->value('id');
        $personnes = [
            'dirigeant' => $this->promoteur->id, 'fonction_dirigeant_p' => $fonction, 'capital_dirigeant' => '60',
            'associes' => [$this->conjoint->id, ''], 'fonction_associes' => [$fonction, ''], 'capital_associes' => ['40', ''],
            'commissaire' => ['', ''], 'qualite_commissaire' => ['0', '1'], 'notaire' => '',
            'montant_capital' => '1000000', 'capital_en_numeraire' => '1000000', 'capital_en_nature' => '0', 'montant_action' => '10000', 'nombre_action' => '100',
        ];

        foreach ([0 => 'sans CPC', 1 => 'avec CPC'] as $cpc => $cas) {
            $nom = $this->nomEntreprise('SARL '.$cpc);
            // Une page ouverte avant la mise à jour envoie encore l'ancienne forme de la signature : elle doit rester acceptée
            $ancienne = $cpc ? ['signed' => 'data:image/png;base64,'.self::PNG] : [];
            $reponse = $this->post('/store/demande', $ancienne + $personnes + ($cpc ? ['ccp_es' => 'on'] : []) + $this->saisieDemande('M1', $nom, $lieu));
            $demande = Demande::where('commercial_name', $nom)->first();
            $this->exiger('Société '.$cas.' : la demande est enregistrée', $reponse->getStatusCode() === 200 && $demande, $this->raison($reponse));
            $tarif = $this->tarif('M1', $cpc);
            $this->verifier('Société '.$cas.' : montant à payer '.$this->francs($tarif->montant_total),
                (int) $demande->montant_total === (int) $tarif->montant_total && (int) $demande->avecCPC === $cpc, 'enregistré : '.$this->francs($demande->montant_total));
            $this->societe = $this->societe ?? $demande;
        }

        $dirigeants = DB::table('demande_dirigeants')->where('demande_id', $this->societe->id)->get();
        $dirigeant = $dirigeants->firstWhere('type', 1);
        $associe = $dirigeants->firstWhere('type', 2);
        $this->verifier('Le dirigeant est enregistré avec sa part (60 %)', $dirigeant && (string) $dirigeant->usager_id === (string) $this->promoteur->id && (int) $dirigeant->pourcentage_capital === 60);
        $this->verifier('L\'associé est enregistré avec sa part (40 %)', $associe && (string) $associe->usager_id === (string) $this->conjoint->id && (int) $associe->pourcentage_capital === 40);
        $this->verifier('Les lignes laissées vides (associé, commissaires, notaire) sont ignorées', $dirigeants->count() === 2, $dirigeants->count().' ligne(s) enregistrée(s)');
        $this->verifier('Les 6 pièces et la signature sont rattachées à la demande', $this->piecesRattachees($this->societe, 'es'));
        $reponse = $this->get('/detail/demande/'.$this->societe->id);
        $this->verifier('Le détail de la demande s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));
    }

    // ------------------------------------------------------------------ 5. IFU

    private function etapeIfu(): void
    {
        $remises = ['P1' => (int) config('tarifs.ifu_non_facture.personne_physique'), 'M1' => (int) config('tarifs.ifu_non_facture.personne_morale')];
        foreach ([4 => 'BAZEGA', 9 => 'GANZOURGOU'] as $province => $nomProvince) {
            $lieu = $this->lieu($province);
            foreach (['P1' => 'entreprise individuelle', 'M1' => 'société sans CPC'] as $type => $libelle) {
                $nom = $this->nomEntreprise($nomProvince.' '.$type);
                $reponse = $this->post('/store/demande', $this->saisieDemande($type, $nom, $lieu));
                $demande = Demande::where('commercial_name', $nom)->first();
                if (!$demande) {
                    $this->verifier($nomProvince.', '.$libelle.' : la demande est enregistrée', false, $this->raison($reponse));
                    continue;
                }
                $montant = (int) $this->tarif($type, $type === 'P1' ? 1 : 0)->montant - $remises[$type];
                $total = (int) round($montant * 1.02);
                $this->verifier($nomProvince.', '.$libelle.' : '.$this->francs($montant).' + 2 % = '.$this->francs($total).' à payer',
                    (int) $demande->montant === $montant && (int) $demande->montant_total === $total,
                    'enregistré : '.$this->francs($demande->montant).' et '.$this->francs($demande->montant_total));
                $this->verifier($nomProvince.', '.$libelle.' : rattachée au CEFORE OUA', $demande->organisation_code === 'CEFORE OUA', 'enregistré : '.$demande->organisation_code);
            }
        }
    }

    // ------------------------------------------------------------------ 6. Paiement

    private function etapeOrange(): void
    {
        $demande = $this->individuelle;
        $this->passerelle->oublierReponses();
        $reponse = $this->post('/paiement/orange/index', ['id' => $demande->id]);
        $this->verifier('La page de paiement s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));

        $saisie = ['id' => $demande->id, 'command' => $demande->numero_command, 'montant' => '100', 'numero' => '00000000', 'otp' => '000000'];
        $cas = [
            'Service injoignable' => [null, '120', null],
            'Code faux' => ['990417', '990417', 'incorrect'],
            'Code déjà utilisé' => ['990418', '990418', 'déjà été utilisé'],
            'Paiement refusé par Orange (solde insuffisant, par exemple)' => ['60019', '60019', null],
        ];
        foreach ($cas as $libelle => [$statut, $attendu, $texte]) {
            $this->passerelle->preparerOrange($statut);
            $reponse = $this->post('/paiement/orange/store', $saisie);
            $message = (string) $this->flash('error');
            $this->verifier($libelle.' : demande non payée, message affiché, tentative enregistrée',
                (int) $demande->refresh()->paye === 0 && $message !== '' && ($texte === null || str_contains($message, $texte)) && $this->dernierStatut($demande) === $attendu,
                $this->raison($reponse));
        }

        $this->passerelle->derniereRequete();
        $this->passerelle->preparerOrange('200');
        $reponse = $this->post('/paiement/orange/store', $saisie);
        $xml = (string) ($this->passerelle->derniereRequete()['xml'] ?? '');
        $demande->refresh();
        $this->verifier('Paiement accepté : la demande passe à « payée », avec la date', (int) $demande->paye === 1 && $demande->date_paiement !== null, $this->raison($reponse));
        $this->verifier('Le montant demandé à Orange est celui de la demande, pas celui du formulaire', str_contains($xml, '<amount>'.(int) $demande->montant_total.'</amount>'));
        $this->post('/paiement/orange/index', ['id' => $demande->id]);
        $this->verifier('Demande déjà payée : la page de paiement ne s\'ouvre plus', str_contains((string) $this->flash('message'), 'déjà payée'));
        $reponse = $this->get('/facture/demande/'.$demande->id);
        $pdf = (string) $reponse->getContent();
        $pages = preg_match_all('#/Type /Page\b#', $pdf);
        $this->verifier('La facture se télécharge, sur une seule page', $reponse->getStatusCode() === 200 && str_starts_with($pdf, '%PDF') && $pages === 1, $pages.' page(s), '.$this->raison($reponse));

        $autre = $this->demandeDUnAutre();
        $this->passerelle->preparerOrange('200');
        $reponse = $this->post('/paiement/orange/store', ['id' => $autre->id] + $saisie);
        $this->verifier('La demande d\'un autre promoteur est inaccessible', $reponse->getStatusCode() === 403 && (int) $autre->refresh()->paye === 0);
    }

    private function etapeMoov(): void
    {
        $demande = $this->societe;
        $this->passerelle->oublierReponses();
        $reponse = $this->post('/paiement/moov/index', ['id' => $demande->id]);
        $this->verifier('La page de paiement s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));

        $saisie = ['id' => $demande->id, 'command' => $demande->numero_command, 'montant' => '100', 'numero' => '00000000'];
        $code = $saisie + ['otp' => '000000', 'transId' => 'ESSAI-MOOV'];

        $this->passerelle->preparerMoov(null);
        $reponse = $this->post('/paiement/moov/store', $saisie);
        $this->verifier('Service injoignable : demande non payée, message affiché',
            (int) $demande->refresh()->paye === 0 && str_contains((string) $this->flash('error'), 'injoignable'), $this->raison($reponse));
        $this->passerelle->preparerMoov('10');
        $reponse = $this->post('/paiement/moov/store', $saisie);
        $this->verifier('Solde insuffisant : demande non payée, message affiché',
            (int) $demande->refresh()->paye === 0 && str_contains((string) $this->flash('error'), 'Solde insuffisant'), $this->raison($reponse));

        $this->passerelle->derniereRequete();
        $this->passerelle->preparerMoov('0');
        $reponse = $this->post('/paiement/moov/store', $saisie);
        $requete = $this->passerelle->derniereRequete();
        $this->verifier('Demande de code acceptée : la saisie du code s\'affiche, paiement « en cours »',
            $reponse->getStatusCode() === 200 && str_contains($reponse->getContent(), 'name="otp"') && (int) $demande->refresh()->paye === 2, $this->raison($reponse));
        $this->verifier('Le montant demandé à Moov est celui de la demande, pas celui du formulaire', (int) ($requete['donnees']['amount'] ?? 0) === (int) $demande->montant_total);

        $this->passerelle->preparerMoov('900228');
        $reponse = $this->post('/paiement/moov/verifotp', $code);
        $this->verifier('Code faux ou expiré : demande de nouveau « à payer », message affiché',
            (int) $demande->refresh()->paye === 0 && str_contains((string) $this->flash('error'), 'incorrect'), $this->raison($reponse));

        // Moov ne répond pas au moment de contrôler le code : le promoteur doit garder un message et pouvoir recommencer
        $this->passerelle->preparerMoov('0');
        $this->post('/paiement/moov/store', $saisie);
        $this->passerelle->preparerMoov(null);
        $reponse = $this->post('/paiement/moov/verifotp', $code);
        $this->signaler('Moov injoignable au contrôle du code : un message est affiché', trim((string) $reponse->getContent()) !== '' && $this->flash('error') !== null,
            'page blanche, et la demande reste « en cours de vérification » : le promoteur ne peut plus relancer le paiement');
        $demande->refresh()->update(['paye' => 0]);

        $this->passerelle->preparerMoov('0');
        $this->post('/paiement/moov/store', $saisie);
        $this->passerelle->preparerMoov('0');
        $reponse = $this->post('/paiement/moov/verifotp', $code);
        $demande->refresh();
        $this->verifier('Bon code : la demande passe à « payée », avec la date', (int) $demande->paye === 1 && $demande->date_paiement !== null, $this->raison($reponse));
        $this->post('/paiement/moov/index', ['id' => $demande->id]);
        $this->verifier('Demande déjà payée : la page de paiement ne s\'ouvre plus', str_contains((string) $this->flash('message'), 'déjà payée'));

        // Demande payée d'un autre promoteur, visée en changeant le numéro envoyé par le formulaire
        $autre = $this->demandeDUnAutre(1);
        $this->passerelle->preparerMoov('900228');
        $this->post('/paiement/moov/verifotp', ['id' => $autre->id] + $code);
        $this->signaler('La demande d\'un autre promoteur est inaccessible', (int) $autre->refresh()->paye === 1,
            'un promoteur connecté peut faire repasser la demande payée d\'un autre à « non payée »');
        $this->passerelle->oublierReponses();
    }

    // ------------------------------------------------------------------ Actions communes

    private function deposerPieces(string $type): void
    {
        $attendues = array_keys(PieceJointe::piecesADeposer($type));
        $reponse = $this->get('/process-type-entreprise/'.$type);
        $this->verifier('Le dépôt des pièces s\'affiche', $reponse->getStatusCode() === 200, $this->raison($reponse));

        $deposees = fn () => PieceJointe::where('usager_id', $this->promoteur->id)->whereNull('demande_id')->where('type_entreprise', $type)->pluck('categorie_piece')->unique();
        $infos = ['type_entreprise' => $type, 'reference' => $this->promoteur->CIN, 'date_etablissement' => '2020-01-15'];
        if ($type === 'ei') {
            $this->post('/piece', $infos, ['declaration' => $this->fichier('programme.pdf', '<?php echo 1;')]);
            $this->verifier('Fichier qui n\'est pas un PDF malgré son nom : refusé', $this->erreurSaisie('declaration') !== null && $deposees()->isEmpty());
        }

        $fichiers = [];
        foreach ($attendues as $categorie) {
            $fichiers[$categorie] = $categorie === 'photo_didentite' ? $this->fichier('photo.png', base64_decode(self::PNG)) : $this->pdf($categorie.'.pdf');
        }
        $this->post('/piece', $infos, array_diff_key($fichiers, ['declaration' => 1]));
        $this->verifier('Pièce manquante : signalée, on ne passe pas au formulaire', str_contains((string) $this->flash('error'), 'manque encore une pièce'));
        $reponse = $this->post('/piece', $infos, ['declaration' => $this->pdf('declaration.pdf')]);
        $this->exiger('Les '.count($attendues).' pièces sont enregistrées', $deposees()->count() === count($attendues) && str_ends_with((string) $reponse->headers->get('Location'), '/create/demande'), $this->raison($reponse));
    }

    private function saisieDemande(string $type, string $nom, object $lieu): array
    {
        $activite = DB::table('activites')->whereNotNull('category_code')->orderBy('id')->first();

        return [
            'type_request' => $type, 'nom_commercial' => $nom, 'enseigne' => $nom, 'sigle' => 'ESSAI', 'type_etablissement' => 'Principal',
            'forme_juridique_pp' => DB::table('forme_juridiques')->where('company_type', 'EI')->min('code'),
            'forme_juridique_es' => DB::table('forme_juridiques')->where('company_type', 'ES')->min('code'),
            'secteur_activite' => $activite->secteur_activite, 'activite_principale' => $activite->Code, 'objet_social' => 'Essai automatique',
            'chiffre_daffaire_previsionnel' => '1000000', 'employee_permanant' => '1', 'employee_temporaire' => '0', 'employee_etranger' => '0',
            'region_entreprise' => $lieu->region, 'province_entreprise' => $lieu->province, 'commune_entreprise' => $lieu->commune, 'arrondissement_entreprise' => $lieu->arrondissement, 'secteur_entreprise' => $lieu->secteur,
            'mobile_1' => '00000000', 'adresse' => 'ADRESSE D\'ESSAI', 'email' => $this->email, 'boite_postale' => 'NP',
            'lot' => '1', 'section' => 'A', 'parcelle' => '1', 'type_terrain' => '0', 'usage' => DB::table('usage_terrains')->min('Code'), 'superficie' => '100',
            'signed' => self::PNG, // sans « data:image/png;base64, », comme les pages l'envoient (refusé par le proxy du site)
        ];
    }

    private function piecesRattachees(Demande $demande, string $type): bool
    {
        $rattachees = PieceJointe::where('demande_id', $demande->id)->pluck('categorie_piece')->all();

        return array_diff(array_merge(array_keys(PieceJointe::piecesADeposer($type)), ['Signature']), $rattachees) === [];
    }

    private function verifierSignature(Demande $demande): void
    {
        $signature = PieceJointe::where('demande_id', $demande->id)->where('type_piece', 'Signature')->first();
        $reponse = $signature ? $this->get('/piecejointe/voir/'.$signature->id) : null;
        $this->verifier('La signature s\'affiche', $reponse && $reponse->getStatusCode() === 200, $reponse ? $this->raison($reponse) : 'pièce absente');
    }

    /** Copie d'une demande au nom d'une autre personne (le conjoint, qui n'a pas de compte). */
    private function demandeDUnAutre(int $paye = 0): Demande
    {
        $copie = ($this->societe ?? $this->individuelle)->replicate(['date_paiement', 'date_initiation']);
        $copie->forceFill(['usager_id' => $this->conjoint->id, 'numero_command' => 'ESSAI'.$this->suffixe.$paye, 'numero_demande' => 'ESSAI-'.$this->suffixe.'-'.$paye, 'paye' => $paye])->save();

        return $copie;
    }

    private function dernierStatut(Demande $demande): ?string
    {
        $statut = Paiement::where('numero_demande', $demande->numero_command)->orderByDesc('id')->value('statut');

        return $statut === null ? null : (string) $statut;
    }

    // ------------------------------------------------------------------ Données de référence

    /** Lieu choisi comme dans les formulaires, par les listes en cascade (commune sans arrondissement : son propre code). */
    private function lieu($province): object
    {
        $p = DB::table('provinces')->where('id', $province)->first();
        $commune = $p ? DB::table('commune_departements as c')->where('c.province_code', $p->id)
            ->whereIn('c.id', DB::table('secteur_villages')->select('commune_code'))->orderBy('c.id')->value('c.id') : null;
        $arrondissement = $commune ? $this->premierChoix('arrondissements', $commune) : null;
        $secteur = $arrondissement ? $this->premierChoix('secteur_villages', $arrondissement) : null;
        if (!$secteur) {
            throw new \RuntimeException('Les listes commune / arrondissement / secteur ne proposent aucun lieu pour la province '.($p->name ?? $province).'.');
        }

        return (object) ['region' => $p->region_code, 'province' => $p->id, 'commune' => $commune, 'arrondissement' => $arrondissement, 'secteur' => $secteur];
    }

    private function premierChoix(string $table, $parent): ?string
    {
        $choix = json_decode((string) $this->get('/valeur?'.http_build_query(['table' => $table, 'valeur_actuel' => $parent]))->getContent(), true);

        return isset($choix[0]['id']) ? (string) $choix[0]['id'] : null;
    }

    private function civilite(string $libelle): string
    {
        return (string) DB::table('valeurs')->where('parametre_id', 15)->where('libelle', $libelle)->value('code');
    }

    private function nationalite(): string
    {
        return (string) (DB::table('valeurs')->where('parametre_id', 6)->where('libelle', 'like', 'Burkin%')->value('code') ?? '37');
    }

    private function nipLibre(): string
    {
        do {
            $nip = '9999'.str_pad((string) random_int(0, 9999999999999), 13, '0', STR_PAD_LEFT);
        } while (DB::table('usagers')->where('CIN', $nip)->exists());

        return $nip;
    }

    private function tarif(string $type, int $cpc): object
    {
        return DB::table('montant_demandes')->where('type', $type)->where('avecCPC', $cpc)->first();
    }

    private function nomEntreprise(string $cas): string
    {
        return DonneesEssai::PREFIXE.' '.$cas.' '.$this->suffixe;
    }

    private function francs($montant): string
    {
        return number_format((float) $montant, 0, ',', ' ').' FCFA';
    }

    private function pdf(string $nom): UploadedFile
    {
        return $this->fichier($nom, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    }

    private function fichier(string $nom, string $contenu): UploadedFile
    {
        $chemin = $this->dossier.DIRECTORY_SEPARATOR.Str::random(20);
        file_put_contents($chemin, $contenu);

        return new UploadedFile($chemin, $nom, null, null, true);
    }

    // ------------------------------------------------------------------ Navigateur

    private function get(string $adresse): Response
    {
        return $this->envoyer('GET', $adresse);
    }

    private function post(string $adresse, array $donnees = [], array $fichiers = [], bool $ajax = false): Response
    {
        return $this->envoyer('POST', $adresse, ['_token' => $this->app['session.store']->token()] + $donnees, $fichiers, $ajax);
    }

    private function envoyer(string $methode, string $adresse, array $donnees = [], array $fichiers = [], bool $ajax = false): Response
    {
        // Chaque requête repart de la session (cookies), comme dans un navigateur : rien n'est gardé de la précédente
        Auth::forgetGuards();
        Cookie::flushQueuedCookies();
        $this->erreurs = [];

        $site = parse_url((string) config('app.url'));
        $racine = ($site['scheme'] ?? 'http').'://'.($site['host'] ?? 'localhost').(isset($site['port']) ? ':'.$site['port'] : '');
        $serveur = ['HTTP_USER_AGENT' => 'essai:parcours', 'HTTP_ACCEPT' => $ajax ? 'application/json' : 'text/html'];
        if ($ajax) {
            $serveur['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        }
        $requete = Request::create($racine.$adresse, $methode, $donnees, $this->cookies, $fichiers, $serveur);
        $reponse = $this->app->make(Kernel::class)->handle($requete);

        foreach ($reponse->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $cookie->getValue();
            }
        }
        // Une erreur SQL grave peut annuler la transaction côté serveur : on s'arrête avant d'écrire pour de vrai
        if ((int) DB::selectOne('SELECT @@TRANCOUNT AS n')->n === 0) {
            throw new TransactionPerdueException('La transaction d\'essai a été interrompue par SQL Server : parcours arrêté.');
        }

        return $reponse;
    }

    private function estConnecte(): bool
    {
        // Page réservée aux connectés ; sans fiche promoteur, elle renvoie vers la création de la fiche, jamais vers la connexion
        $reponse = $this->get('/show/demande');

        return $reponse->getStatusCode() === 200;
    }

    private function flash(string $cle)
    {
        return $this->app['session.store']->get($cle);
    }

    private function erreurSaisie(string $champ): ?string
    {
        $erreurs = $this->app['session.store']->get('errors');

        return $erreurs && $erreurs->has($champ) ? $erreurs->first($champ) : null;
    }

    private function refusChamp(Response $reponse, string $champ): bool
    {
        return $reponse->getStatusCode() === 422 && isset(json_decode((string) $reponse->getContent(), true)['errors'][$champ]);
    }

    /** Pourquoi une action n'a pas donné le résultat attendu : code HTTP, message affiché, erreur notée par l'application. */
    private function raison(Response $reponse): string
    {
        $morceaux = ['HTTP '.$reponse->getStatusCode()];
        if ($reponse->headers->has('Location')) {
            $morceaux[] = 'renvoi vers '.parse_url((string) $reponse->headers->get('Location'), PHP_URL_PATH);
        }
        $erreurs = $this->app['session.store']->get('errors');
        if ($erreurs && $erreurs->any()) {
            $morceaux[] = 'saisie : '.implode(' ', $erreurs->all());
        } elseif ($this->flash('error')) {
            $morceaux[] = 'message : '.$this->flash('error');
        }
        $json = json_decode((string) $reponse->getContent(), true);
        if (is_array($json) && isset($json['message'])) {
            $morceaux[] = 'message : '.$json['message'];
        }
        if ($this->erreurs) {
            $morceaux[] = 'journal : '.Str::limit(end($this->erreurs), 400);
        }

        return implode(' ; ', $morceaux);
    }

    // ------------------------------------------------------------------ Résultats

    private function etape(string $titre, Closure $actions, bool $possible = true): bool
    {
        ($this->afficher)(self::TITRE, $titre, null);
        if (!$possible) {
            $this->noter(self::NON_FAIT, 'Étape impossible : une étape précédente a échoué', null);
            return false;
        }
        try {
            $actions();
            return true;
        } catch (EtapeInterrompueException $e) {
            $this->noter(self::NON_FAIT, 'Suite de l\'étape', 'le contrôle ci-dessus est indispensable pour continuer');
        } catch (TransactionPerdueException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->noter(self::ECHEC, 'Erreur inattendue pendant l\'étape', $e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');
        }

        return false;
    }

    private function verifier(string $texte, $condition, ?string $detail = null): bool
    {
        $this->noter($condition ? self::REUSSI : self::ECHEC, $texte, $condition ? null : $detail);

        return (bool) $condition;
    }

    /** Contrôle indispensable à la suite de l'étape. */
    private function exiger(string $texte, $condition, ?string $detail = null): void
    {
        if (!$this->verifier($texte, $condition, $detail)) {
            throw new EtapeInterrompueException();
        }
    }

    /** Faiblesse connue : « à corriger » tant qu'elle existe, « OK » une fois corrigée. */
    private function signaler(string $texte, $condition, string $detail): void
    {
        $this->noter($condition ? self::REUSSI : self::A_CORRIGER, $texte, $condition ? null : $detail);
    }

    private function noter(string $etat, string $texte, ?string $detail): void
    {
        $this->totaux[$etat]++;
        ($this->afficher)($etat, $texte, $detail);
    }
}
