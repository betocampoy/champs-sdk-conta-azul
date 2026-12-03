<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Support;

/**
 * Sugere, pelo nome, qual item do Conta Azul corresponde a um item da aplicação (categoria, centro
 * de custo, conta). É só SUGESTÃO para a tela de de-para: o usuário confirma. Nunca use para
 * decidir sozinho para onde um lançamento vai.
 *
 * Regra: nome igual ignorando caixa, acento, pontuação e espaços repetidos; se não houver, o único
 * item cujo nome contém o outro (ou vice-versa). Empate = sem sugestão.
 */
final class SugestaoDePara
{
    private function __construct() {}

    /**
     * @param array<string, string> $opcoes id => nome, do Conta Azul
     * @return ?string o id sugerido
     */
    public static function sugerir(string $nomeLocal, array $opcoes): ?string
    {
        $alvo = self::normalizar($nomeLocal);
        if ($alvo === '') {
            return null;
        }

        $iguais = [];
        $contidos = [];
        foreach ($opcoes as $id => $nome) {
            $normalizado = self::normalizar($nome);
            if ($normalizado === '') {
                continue;
            }
            if ($normalizado === $alvo) {
                $iguais[] = (string) $id;
            } elseif (str_contains($normalizado, $alvo) || str_contains($alvo, $normalizado)) {
                $contidos[] = (string) $id;
            }
        }

        if (count($iguais) === 1) {
            return $iguais[0];
        }

        return $iguais === [] && count($contidos) === 1 ? $contidos[0] : null;
    }

    public static function normalizar(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);
        $texto = (string) preg_replace('/[^a-z0-9]+/', ' ', $texto);

        return trim((string) preg_replace('/\s+/', ' ', $texto));
    }
}
