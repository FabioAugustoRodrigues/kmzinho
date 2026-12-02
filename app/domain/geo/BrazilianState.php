<?php

namespace app\domain\geo;

/**
 * The 27 federative units (UF) of Brazil: 26 states plus the Federal District.
 */
final class BrazilianState
{
    private const NAMES = [
        'AC' => 'Acre',
        'AL' => 'Alagoas',
        'AP' => 'Amapá',
        'AM' => 'Amazonas',
        'BA' => 'Bahia',
        'CE' => 'Ceará',
        'DF' => 'Distrito Federal',
        'ES' => 'Espírito Santo',
        'GO' => 'Goiás',
        'MA' => 'Maranhão',
        'MT' => 'Mato Grosso',
        'MS' => 'Mato Grosso do Sul',
        'MG' => 'Minas Gerais',
        'PA' => 'Pará',
        'PB' => 'Paraíba',
        'PR' => 'Paraná',
        'PE' => 'Pernambuco',
        'PI' => 'Piauí',
        'RJ' => 'Rio de Janeiro',
        'RN' => 'Rio Grande do Norte',
        'RS' => 'Rio Grande do Sul',
        'RO' => 'Rondônia',
        'RR' => 'Roraima',
        'SC' => 'Santa Catarina',
        'SP' => 'São Paulo',
        'SE' => 'Sergipe',
        'TO' => 'Tocantins',
    ];

    /**
     * @return string[] the 27 codes, alphabetically
     */
    public static function codes(): array
    {
        $codes = array_keys(self::NAMES);
        sort($codes);

        return $codes;
    }

    public static function isValid(string $code): bool
    {
        return isset(self::NAMES[strtoupper(trim($code))]);
    }

    public static function name(string $code): ?string
    {
        return self::NAMES[strtoupper(trim($code))] ?? null;
    }
}
