<?php

namespace App\Services\Chat;

/**
 * Pedido de cancelamento de compra, oferecido ao modelo como function tool.
 *
 * O servidor não cancela nada e não vê as compras: a tool só faz a resposta
 * voltar com `action`, e o widget abre o fluxo no navegador da pessoa, com a
 * sessão dela no site. Só é oferecida quando o widget avisa que sabe abrir.
 */
class CancelPurchaseAction
{
    /** Valor enviado pelo widget em `capabilities` e devolvido em `action`. */
    public const NAME = 'cancelar_compra';

    public const TOOL = 'abrir_cancelamento';

    /** Usado se o modelo chamar a tool e não escrever nada. */
    public const FALLBACK = 'Vamos lá. Siga as opções logo abaixo para escolher a compra que você quer cancelar.';

    /** O mesmo, para quem ainda não entrou na conta do site. */
    public const FALLBACK_LOGIN = 'Para cancelar, primeiro entre na sua conta pelo link logo abaixo. Depois, volte aqui e peça o cancelamento de novo.';

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => self::TOOL,
                'description' => 'Abre, dentro do chat, a lista de compras da pessoa para ela mesma cancelar. '
                    .'Chame quando ela quiser cancelar, desmarcar ou desistir de um ingresso que já tem, disser que não vai mais poder ir, ou perguntar como cancelar. '
                    .'Não chame para trocar data ou titular, para transferir ingresso, nem para dúvida sobre uma reserva que ela ainda não fez. '
                    .'Esta ação não cancela nada: quem confirma é a pessoa, na lista.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => new \stdClass,
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public static function instructions(): string
    {
        return 'Cancelamento neste chat: a pessoa pode cancelar a compra por aqui. Quando ela quiser cancelar um ingresso que já tem, chame '.self::TOOL.', mesmo que já tenha chamado antes nesta conversa: ela pode ter entrado na conta depois. '
            .'Isto vale mais do que qualquer texto acima que diga que o cancelamento não é feito pelo chat ou que mande cancelar em outra página. '
            .'O cancelamento é da compra inteira, não de um ingresso só. '
            .'Você não vê as compras nem o resultado: nunca diga que algo foi cancelado. Se perguntarem se deu certo, oriente a ver a situação em "Minhas compras", no site. '
            .'Nunca peça senha, CPF nem número da compra.';
    }

    public static function fallback(?bool $loggedIn): string
    {
        return $loggedIn === false ? self::FALLBACK_LOGIN : self::FALLBACK;
    }

    /**
     * Resultado entregue ao modelo depois que ele chama a tool.
     *
     * Com null (widget antigo em cache, que não informa o login) vale o texto da lista.
     */
    public static function result(?bool $loggedIn = null): string
    {
        if ($loggedIn === false) {
            return (string) json_encode([
                'situacao' => 'A pessoa ainda não entrou na conta do site. Logo abaixo da sua resposta vai aparecer o link para entrar; a lista de compras não será aberta agora. Nada foi cancelado.',
                'como_responder' => 'Escreva uma ou duas frases: diga que, para cancelar, primeiro ela precisa entrar na conta pelo link logo abaixo e, depois, voltar a este chat e pedir o cancelamento de novo. '
                    .'Não diga para escolher a compra abaixo. Não escreva outro link nem passo a passo do site. '
                    .'Se a mensagem tinha outra pergunta, responda também.',
            ], JSON_UNESCAPED_UNICODE);
        }

        return (string) json_encode([
            'situacao' => 'A lista de compras será aberta logo abaixo da sua resposta. Nada foi cancelado ainda.',
            'como_responder' => 'Escreva uma ou duas frases: diga que ela pode escolher a compra e confirmar o cancelamento logo abaixo. '
                .'Não passe link nem passo a passo do site, e não mande entrar na conta: se for preciso, a própria lista pede. '
                .'Se a mensagem tinha outra pergunta, responda também.',
        ], JSON_UNESCAPED_UNICODE);
    }
}
