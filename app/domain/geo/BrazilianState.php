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

    /** IBGE's numeric code of each unit: the first two digits of its municipalities' codes. */
    private const IBGE_CODES = [
        'RO' => 11, 'AC' => 12, 'AM' => 13, 'RR' => 14, 'PA' => 15, 'AP' => 16, 'TO' => 17,
        'MA' => 21, 'PI' => 22, 'CE' => 23, 'RN' => 24, 'PB' => 25, 'PE' => 26, 'AL' => 27, 'SE' => 28, 'BA' => 29,
        'MG' => 31, 'ES' => 32, 'RJ' => 33, 'SP' => 35,
        'PR' => 41, 'SC' => 42, 'RS' => 43,
        'MS' => 50, 'MT' => 51, 'GO' => 52, 'DF' => 53,
    ];

    public static function ibgeCode(string $code): ?int
    {
        return self::IBGE_CODES[strtoupper(trim($code))] ?? null;
    }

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
