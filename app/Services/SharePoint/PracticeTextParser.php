<?php

namespace App\Services\SharePoint;

/**
 * Dati di una pratica e del suo cliente che si leggono con le regex dal testo dei documenti (senza AI). Il riconoscimento è sul contenuto,
 * non sul tipo assegnato: il documento deve contenere il cognome dell'intestatario (o il suo codice fiscale) e le diciture fisse del modello.
 *
 * Datore di lavoro (cliente.employer): codice fiscale o partita IVA a 11 cifre con checksum valido, con il nome che lo precede sulla stessa riga,
 * solo nelle buste paga, cedolini e CU; se nel documento ce n'è più d'uno non si sceglie.
 *
 * Campi: pratica.rata e pratica.nrate (SECCI, atto di benestare), cliente.salary_quote (quota cedibile INPS), cliente.birth_date (certificato di pensione OBIS/M).
 */
class PracticeTextParser
{
    /**
     * @return list<array{target: 'pratica'|'client', field: string, value: string|int|float, source: string}>
     */
    public function parse(string $text, string $surname, ?string $taxCode): array
    {
        $text = (string) preg_replace('/[ \t]+/u', ' ', str_replace("\u{00A0}", ' ', $text));
        $upper = mb_strtoupper($text);
        $surname = mb_strtoupper(trim($surname));
        $belongsToHolder = ($taxCode !== null && $taxCode !== '' && str_contains($upper, mb_strtoupper($taxCode)))
            || ($surname !== '' && preg_match('/(?<![\p{L}])'.preg_quote($surname, '/').'(?![\p{L}])/u', $upper) === 1);

        if (! $belongsToHolder) {
            return [];
        }

        $found = [];

        if (preg_match('/Comunicazione quota cedibile n\./i', $text) === 1 && preg_match('/quota cedibile[^€]{0,200}?pari a\s*€\s*([\d.]+,\d{2})\s*mensili/isu', $text, $m) === 1) {
            $found[] = ['target' => 'client', 'field' => 'salary_quote', 'value' => $this->decimal($m[1]), 'source' => 'quota_cedibile_inps'];
        }

        if (preg_match('/Certificato di Pensione/i', $text) === 1 && $taxCode !== null && $taxCode !== '' && str_contains($upper, mb_strtoupper($taxCode))
            && preg_match('/Nato il\s*(\d{2})\/(\d{2})\/(\d{4})/i', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            $found[] = ['target' => 'client', 'field' => 'birth_date', 'value' => "{$m[3]}-{$m[2]}-{$m[1]}", 'source' => 'certificato_pensione_obis'];
        }

        if (preg_match('/Importo Rata\s*(?:Euro|€)\s*([\d.]+,\d{2})/iu', $text, $rata) === 1 && preg_match('/Numero Rate\s*(\d{1,3})\b/i', $text, $rate) === 1) {
            $found[] = ['target' => 'pratica', 'field' => 'rata', 'value' => $this->decimal($rata[1]), 'source' => 'secci'];
            $found[] = ['target' => 'pratica', 'field' => 'nrate', 'value' => (int) $rate[1], 'source' => 'secci'];
        } elseif (preg_match('/Atto di Benestare/i', $text) === 1 && preg_match('/trattenuta (?:mensile )?di\s*(?:€|euro)?\s*([\d.]+,\d{2})/iu', $text, $m) === 1) {
            $found[] = ['target' => 'pratica', 'field' => 'rata', 'value' => $this->decimal($m[1]), 'source' => 'benestare'];
        }

        if ($employer = $this->employer($text)) {
            $found[] = ['target' => 'client', 'field' => 'employer', 'value' => $employer, 'source' => 'datore_di_lavoro'];
        }

        return $found;
    }

    /** Il datore di lavoro come «partita IVA|nome», oppure null se non si riconosce con certezza. */
    private function employer(string $text): ?string
    {
        if (preg_match('/busta paga|cedolino|retribuzione|competenze|certificazione unica|sostituto d.imposta|datore di lavoro/i', $text) !== 1) {
            return null;
        }

        $flat = trim((string) preg_replace('/[\s|]+/u', ' ', $text));
        $employers = [];
        $pattern = '/(?i:Ditta|Azienda|Ragione sociale|PAGINA|Datore di lavoro|Ente)\s*:?\s*(?<name>[\p{Lu}0-9][\p{Lu}0-9 .&\'’\/-]{3,70}?)\s+(?:(?i:VIA|VIALE|V\.LE|PIAZZA|P\.ZZA|CORSO|LOCALITA|C\.DA|CONTRADA)\b[^:]{0,90}?)?(?i:COD\.?\s*FISC(?:ALE)?|C\.?\s?F\.?|P\.?\s?IVA(?: e C\.?F\.?)?)\s*[:.\s]*(?<number>\d{11})(?!\d)/u';

        if (preg_match_all($pattern, $flat, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $name = $this->cleanEmployerName($m['name']);

                if ($this->validVatNumber($m['number']) && mb_strlen($name) >= 5) {
                    $employers[$m['number']] = $name;
                }
            }
        }

        if ($employers === [] && str_contains($text, '80078750587')) {
            return '80078750587|INPS ISTITUTO NAZIONALE DELLA PREVIDENZA SOCIALE';
        }

        return count($employers) === 1 ? array_key_first($employers).'|'.reset($employers) : null;
    }

    /** Toglie dal nome la paginazione, i frammenti di IBAN o trattini che lo precedono e quanto segue la forma giuridica. */
    private function cleanEmployerName(string $raw): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $raw));
        $name = (string) preg_replace('/\s*PAG\.? ?\d+.*$/u', '', $name);

        if (($page = strrpos($name, 'PAGINA ')) !== false) {
            $name = substr($name, $page + 7);
        }

        if (preg_match('/^(.*?\b(?:S\.?R\.?L\.?S?|S\.?P\.?A\.?|S\.?A\.?S\.?|S\.?N\.?C\.?))(?![\p{L}])/u', $name, $m) === 1) {
            $name = $m[1];
        } elseif (str_contains($name, ' - ')) {
            $name = trim(substr($name, (int) strrpos($name, ' - ') + 3));
        }

        return trim($name, ' .,-');
    }

    /** Checksum della partita IVA italiana (algoritmo di Luhn sulle prime 10 cifre). */
    private function validVatNumber(string $number): bool
    {
        $sum = 0;

        for ($i = 0; $i < 10; $i++) {
            $digit = (int) $number[$i];

            if ($i % 2 === 1) {
                $digit *= 2;
                $digit = $digit > 9 ? $digit - 9 : $digit;
            }

            $sum += $digit;
        }

        return (10 - $sum % 10) % 10 === (int) $number[10];
    }

    private function decimal(string $italian): float
    {
        return (float) str_replace(',', '.', str_replace('.', '', $italian));
    }
}
