<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\Setting;
use Carbon\CarbonInterface;

class LegalContractRenderer
{
    public function render(Loan $loan, CarbonInterface $asOf): string
    {
        $loan->loadMissing('client');
        $template = Setting::where('key', 'legal_contract_template')->value('value')
            ?: "CONTRATO DE PRÃ‰STAMO\n\nCliente: {client_name}\nCÃ©dula: {client_national_id}\nDirecciÃ³n: {client_address}\nTelÃ©fono: {client_phone}\n\nPrÃ©stamo: {loan_code}\nFecha de inicio: {loan_start_date}\nMonto principal: {loan_amount}\nGastos legales: {legal_fee_amount}\n\nFecha de generaciÃ³n: {today_date}\n";
        $client = $loan->client;
        $replacements = [
            '{client_name}' => trim($client->first_name . ' ' . $client->last_name),
            '{client_national_id}' => $client->national_id,
            '{client_address}' => $client->address ?? 'N/A',
            '{client_phone}' => $client->phone ?? 'N/A',
            '{client_email}' => $client->email ?? 'N/A',
            '{loan_code}' => $loan->code,
            '{loan_start_date}' => $loan->start_date?->format('Y-m-d'),
            '{loan_amount}' => number_format((float) $loan->principal_initial, 2),
            '{legal_fee_amount}' => number_format((float) $loan->legal_fee_amount, 2),
            '{today_date}' => $asOf->format('Y-m-d'),
        ];
        return str_replace(array_keys($replacements), array_values($replacements), $template);
    }
}
