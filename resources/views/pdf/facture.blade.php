@php
    // Images lues sur le disque et non par leur adresse web : le serveur de production n'atteint pas toujours sa propre adresse publique.
    $image = fn ($nom) => 'data:image/jpeg;base64,'.base64_encode(file_get_contents(public_path('frontend/images/'.$nom)));
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Facture {{ $demande->numero_demande }}</title>
    <style type="text/css">
        @page { margin: 40px 50px 60px 50px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 13px; color: #111; margin: 0; }
        p { margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: middle; }

        /* Logo en fond de page */
        .filigrane { position: fixed; top: 300px; left: 60px; width: 574px; opacity: 0.09; z-index: -1; }

        .entete { border-bottom: 5px solid #0000ff; }
        .entete td { padding-bottom: 8px; }
        .entete .logo { width: 125px; }
        .entete .nom { font-weight: bold; font-size: 14px; margin-bottom: 5px; }
        .entete .coordonnees { font-size: 12px; line-height: 1.4; }
        .reference { text-align: right; font-weight: bold; margin: 8px 0 16px 0; }

        .infos td { padding: 5px 0; vertical-align: top; }
        .infos .libelle { width: 150px; font-weight: bold; }

        .cadre { margin-top: 18px; }
        .cadre td { border: 1px solid #333; padding: 7px 9px; }
        .cadre .titre { background-color: #eeeeee; font-weight: bold; }
        .cadre .montant { width: 150px; text-align: right; font-weight: bold; font-size: 15px; }

        .bas { margin-top: 18px; }
        .bas .qr { width: 110px; text-align: right; }

        .pied { position: fixed; bottom: -30px; left: 0; right: 0; border-top: 5px solid #0000ff; padding-top: 6px; font-size: 11px; }
    </style>
</head>
<body>
    <img class="filigrane" src="{{ $image('CEFORE.jpg') }}" alt="">

    <div class="pied">Imprimé le {{ date('d-m-Y à H:i') }}</div>

    <table class="entete">
        <tr>
            <td class="logo"><img src="{{ $image('CEFORE1.jpg') }}" width="108" height="72" alt="CEFORE"></td>
            <td>
                <p class="nom">CENTRE DE FORMALITE DES ENTREPRISES DU BURKINA FASO (CEFORE)</p>
                <div class="coordonnees">
                    132, Avenue de Lyon - 11 BP 379 Ouagadougou 11 Burkina Faso<br>
                    Tel : (00226) 25 39 80 60/61 Fax : (00226) 25 39 80 62<br>
                    Email : info@me.bf Site Web : www.me.bf
                </div>
            </td>
        </tr>
    </table>
    <p class="reference">ENR/ CEFORE/ 11- REV1</p>

    <table class="infos">
        <tr>
            <td class="libelle">FACTURE N° :</td>
            <td><strong>{{ $demande->numero_demande }}</strong> du {{ date('d-m-Y à H:i', strtotime($demande->date_paiement)) }}</td>
        </tr>
        <tr>
            <td class="libelle">DATE CEFORE :</td>
            <td>{{ !empty($demande->DateFacture) && strtotime($demande->DateFacture) ? date('d-m-Y', strtotime($demande->DateFacture)) : 'Aucune date disponible' }}</td>
        </tr>
        <tr>
            <td class="libelle">Promoteur :</td>
            <td>{{ $demande->legal_rep_name }}</td>
        </tr>
        <tr>
            <td class="libelle">Téléphone :</td>
            <td>{{ $usager->Phone_No_ }} - {{ $usager->Tel_Bureau }}</td>
        </tr>
        <tr>
            <td class="libelle">Raison Sociale :</td>
            <td>{{ $demande->commercial_name }}</td>
        </tr>
        <tr>
            <td class="libelle">Contact Entreprise :</td>
            <td>{{ $demande->mobile_1 }} - {{ $demande->tel_bureau }}</td>
        </tr>
    </table>

    <table class="cadre">
        <tr><td class="titre">FORMALITES SOUSCRITES</td></tr>
        <tr><td>RCCM - REGISTRE DU COMMERCE ET DU CRÉDIT MOBILIER</td></tr>
        <tr><td>CNSS - CAISSE NATIONALE DE SÉCURITÉ SOCIALE</td></tr>
        <tr><td>IFU - IDENTIFIANT FISCAL UNIQUE</td></tr>
        @if($demande->avecCPC==1)
        <tr><td>CPC - CARTE PROFESSIONNELLE DE COMMERÇANT</td></tr>
        <tr><td>IMPRIME CPC - IMPRIMÉ CARTE PROFESSIONNELLE DE COMMERÇANT</td></tr>
        @endif
        <tr><td>SEMINAIRE DE FORMATION EN GESTION D'ENTREPRISES</td></tr>
        @if($demande->company_type=="ES")
        <tr><td>ANNONCES LEGALES</td></tr>
        @endif
    </table>

    <table class="cadre">
        <tr>
            <td class="titre">TOTAL FACTURE :</td>
            <td class="montant">{{ number_format((float) $demande->montant_total, 0, ',', ' ') }}</td>
        </tr>
    </table>

    <table class="bas">
        <tr>
            <td>
                <p><strong>NB : Le montant est exprimé en FCFA</strong></p>
                <p style="margin-top: 22px; text-align: center;"><strong>CEFORE/MEBF</strong></p>
            </td>
            <td class="qr"><img src="data:image/svg+xml;base64,{{ $qrCode }}" width="100" height="100" alt="Code QR"></td>
        </tr>
    </table>
</body>
</html>
