<?php

namespace App\Support;

use ZipArchive;

/**
 * Classeur Excel (.xlsx) simple, à plusieurs feuilles, sans bibliothèque externe (extension zip, intégrée à PHP 8.1).
 * Les nombres et les dates restent de vrais nombres et de vraies dates (tri et calculs possibles dans Excel).
 * Les textes sont écrits comme tels : un texte commençant par « = » n'est jamais interprété comme une formule.
 */
class ClasseurExcel
{
    // Positions des styles dans styles()
    private const NORMAL = 0, TITRE = 1, ENTETE = 2, ENTIER = 3, DATE = 4, TOTAL = 5, NOTE = 6;

    private array $feuilles = [];

    /**
     * Ajoute une feuille : un titre, une note (période, CEFORE...), les en-têtes, les lignes et, au besoin, une ligne de total.
     *
     * @param string   $nom      nom de l'onglet (31 caractères au plus)
     * @param string[] $entetes
     * @param iterable $lignes   tableaux de valeurs : texte, nombre, date (DateTimeInterface) ou null
     */
    public function feuille(string $nom, string $titre, string $note, array $entetes, iterable $lignes, ?array $total = null): self
    {
        $rangees = [
            self::rangee(1, [$titre], self::TITRE),
            self::rangee(2, [$note], self::NOTE),
            self::rangee(4, $entetes, self::ENTETE),
        ];
        $largeurs = array_map(fn ($e) => mb_strlen($e) + 4, $entetes);   // + 4 : flèche du filtre
        $numero = 4;
        foreach ($lignes as $ligne) {
            $ligne = array_values($ligne);
            $rangees[] = self::rangee(++$numero, $ligne);
            foreach ($ligne as $i => $valeur) {
                $longueur = $valeur instanceof \DateTimeInterface ? 16 : mb_strlen((string) $valeur) + 2;
                $largeurs[$i] = max($largeurs[$i] ?? 10, $longueur);
            }
        }
        $derniere = $numero;
        if ($total) {
            $rangees[] = self::rangee(++$numero, $total, self::TOTAL);
        }

        $colonnes = '';
        foreach ($largeurs as $i => $largeur) {
            $colonnes .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.min(60, max(12, $largeur)).'" customWidth="1"/>';
        }
        $this->feuilles[] = [
            'nom' => mb_substr(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $nom), 0, 31),
            'xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                // Titre et en-têtes toujours visibles
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                .'<cols>'.$colonnes.'</cols><sheetData>'.implode('', $rangees).'</sheetData>'
                .($derniere > 4 ? '<autoFilter ref="A4:'.self::lettre(count($entetes) - 1).$derniere.'"/>' : '')
                .'</worksheet>',
        ];

        return $this;
    }

    /** Réponse HTTP de téléchargement. */
    public function telecharger(string $nomFichier)
    {
        return response($this->contenu(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nomFichier.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Contenu binaire du fichier .xlsx. */
    public function contenu(): string
    {
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $relation = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $entete = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $types = $onglets = $liens = '';
        foreach ($this->feuilles as $i => $feuille) {
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="'.$type.'worksheet+xml"/>';
            $onglets .= '<sheet name="'.self::texte($feuille['nom']).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $liens .= '<Relationship Id="rId'.$n.'" Type="'.$relation.'/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $paquet = 'http://schemas.openxmlformats.org/package/2006/';
        $fichiers = [
            '[Content_Types].xml' => $entete.'<Types xmlns="'.$paquet.'content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="'.$type.'sheet.main+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="'.$type.'styles+xml"/>'.$types.'</Types>',
            '_rels/.rels' => $entete.'<Relationships xmlns="'.$paquet.'relationships">'
                .'<Relationship Id="rId1" Type="'.$relation.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $entete.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="'.$relation.'">'
                .'<sheets>'.$onglets.'</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $entete.'<Relationships xmlns="'.$paquet.'relationships">'.$liens
                .'<Relationship Id="rIdStyles" Type="'.$relation.'/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $entete.self::styles(),
        ];
        foreach ($this->feuilles as $i => $feuille) {
            $fichiers['xl/worksheets/sheet'.($i + 1).'.xml'] = $feuille['xml'];
        }

        $chemin = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            $zip = new ZipArchive();
            if ($zip->open($chemin, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Le classeur Excel n’a pas pu être créé.');
            }
            foreach ($fichiers as $nom => $contenu) {
                $zip->addFromString($nom, $contenu);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Le classeur Excel n’a pas pu être enregistré.');
            }

            return file_get_contents($chemin);
        } finally {
            @unlink($chemin);
        }
    }

    private static function rangee(int $numero, array $valeurs, int $style = self::NORMAL): string
    {
        $cellules = '';
        foreach (array_values($valeurs) as $i => $valeur) {
            $ref = self::lettre($i).$numero;
            if ($valeur instanceof \DateTimeInterface) {
                // Date Excel : nombre de jours depuis le 30/12/1899, dans le fuseau de l'application
                $serie = ($valeur->getTimestamp() + $valeur->getOffset()) / 86400 + 25569;
                $cellules .= '<c r="'.$ref.'" s="'.self::DATE.'"><v>'.number_format($serie, 8, '.', '').'</v></c>';
            } elseif (is_int($valeur) || is_float($valeur)) {
                $cellules .= '<c r="'.$ref.'" s="'.($style ?: self::ENTIER).'"><v>'.(is_int($valeur) ? $valeur : number_format($valeur, 2, '.', '')).'</v></c>';
            } elseif ($valeur !== null && $valeur !== '') {
                $cellules .= '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.self::texte((string) $valeur).'</t></is></c>';
            } elseif ($style) {
                $cellules .= '<c r="'.$ref.'" s="'.$style.'"/>';
            }
        }

        return '<row r="'.$numero.'">'.$cellules.'</row>';
    }

    /** Lettre de colonne : 0 → A, 26 → AA. */
    private static function lettre(int $index): string
    {
        $lettre = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $lettre = chr(65 + ($n - 1) % 26).$lettre;
        }

        return $lettre;
    }

    /** Texte sûr pour le XML : caractères de contrôle retirés (Excel refuserait le fichier), 32 767 caractères au plus par cellule. */
    private static function texte(string $texte): string
    {
        $texte = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($texte, 'UTF-8'));

        return htmlspecialchars(mb_substr($texte, 0, 32767), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function styles(): string
    {
        $police = fn ($attributs) => '<font>'.$attributs.'<name val="Calibri"/></font>';
        $format = fn ($nombre, $police, $fond = 0, $bord = 0) => '<xf numFmtId="'.$nombre.'" fontId="'.$police.'" fillId="'.$fond.'" borderId="'.$bord
            .'" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>';

        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy\ hh:mm"/></numFmts>'
            .'<fonts count="5">'.$police('<sz val="11"/>').$police('<b/><sz val="14"/><color rgb="FF0B4A12"/>')
            .$police('<b/><sz val="11"/><color rgb="FFFFFFFF"/>').$police('<b/><sz val="11"/>').$police('<i/><sz val="10"/><color rgb="FF666666"/>').'</fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0B4A12"/></patternFill></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            .'<border><left/><right/><top style="thin"><color rgb="FF0B4A12"/></top><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            // Même ordre que les constantes : normal, titre, en-tête, entier (# ##0), date, total, note
            .'<cellXfs count="7">'.$format(0, 0).$format(0, 1).$format(0, 2, 2).$format(3, 0).$format(164, 0).$format(3, 3, 0, 1).$format(0, 4).'</cellXfs>'
            .'</styleSheet>';
    }
}
