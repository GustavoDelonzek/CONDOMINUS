<!DOCTYPE html>
{{-- Changed this text? Bump privacy.notice_version and privacy.policy_updated_at
     (config/privacy.php) in the same commit: residents acknowledge a version. --}}
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Política de privacidade - Condominus</title>
    <style>
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.6; color: #1f2937; background: #f9fafb; margin: 0; }
        main { max-width: 720px; margin: 0 auto; padding: 24px 20px 48px; background: #fff; }
        h1 { font-size: 1.6rem; margin-bottom: 4px; }
        h2 { font-size: 1.15rem; margin-top: 28px; }
        .meta { color: #6b7280; font-size: 0.9rem; margin-top: 0; }
        table { border-collapse: collapse; width: 100%; font-size: 0.95rem; }
        th, td { border: 1px solid #e5e7eb; padding: 8px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; }
    </style>
</head>
<body>
<main>
    <h1>Política de privacidade</h1>
    <p class="meta">Versão {{ $version }} &middot; atualizada em {{ $updatedAt }}</p>

    <p>
        Esta política explica como os seus dados são usados quando você fala com o
        atendimento do seu condomínio pelo WhatsApp e quando o síndico usa o painel do Condominus.
    </p>

    <h2>Quem é responsável pelos seus dados</h2>
    <ul>
        <li><strong>Controlador:</strong> o condomínio onde você mora, representado pelo síndico. É ele quem decide como os dados são usados.</li>
        <li><strong>Operador:</strong> o Condominus, sistema que o condomínio usa para o atendimento. O Condominus trata os dados só para prestar esse serviço ao condomínio, seguindo as instruções dele.</li>
    </ul>

    <h2>Quais dados usamos</h2>
    <ul>
        <li>Nome, telefone (WhatsApp) e unidade (bloco e apartamento), cadastrados pelo síndico.</li>
        <li>As mensagens que você envia ao bot e as respostas que recebe.</li>
        <li>Ocorrências que você abre (descrição e fotos) e reservas de áreas comuns que você pede.</li>
        <li>A data em que você confirmou sua unidade e deu ciência deste aviso.</li>
    </ul>

    <h2>Para que usamos</h2>
    <ul>
        <li>Identificar você como morador e confirmar a sua unidade.</li>
        <li>Registrar e acompanhar ocorrências e reservas, e avisar você sobre o andamento.</li>
        <li>Permitir que o síndico administre o condomínio.</li>
    </ul>
    <p>Os dados não são vendidos nem usados para propaganda.</p>

    <h2>Base legal</h2>
    <p>
        O tratamento é necessário para a administração do condomínio e para cumprir a convenção e o
        regimento interno (execução de contrato, art. 7º, V, da LGPD; deveres do síndico, art. 1.348 do
        Código Civil) e atende ao legítimo interesse do condomínio em organizar o atendimento aos
        moradores (art. 7º, IX, da LGPD). Por isso o uso não depende do seu consentimento: a
        resposta ao aviso no WhatsApp registra apenas que você está ciente desta política.
    </p>

    <h2>Com quem os dados são compartilhados</h2>
    <ul>
        <li>WhatsApp (Meta): as mensagens passam pela plataforma do WhatsApp.</li>
        <li>Serviço de hospedagem onde o sistema funciona.</li>
    </ul>
    <p>O síndico de um condomínio não vê os dados de moradores de outros condomínios.</p>

    <h2>Por quanto tempo guardamos</h2>
    <table>
        <tr><th>Dado</th><th>Prazo</th></tr>
        <tr><td>Mensagens trocadas com o bot</td><td>{{ $messageRetentionMonths }} meses; depois são apagadas automaticamente.</td></tr>
        <tr><td>Ocorrências, fotos e reservas</td><td>Enquanto você morar no condomínio e, depois, pelo prazo necessário para o condomínio cumprir obrigações legais e se defender de reclamações.</td></tr>
        <tr><td>Cadastro (nome, telefone, unidade)</td><td>Enquanto você tiver vínculo com o condomínio.</td></tr>
    </table>

    <h2>Segurança</h2>
    <p>
        O acesso ao painel exige login. As fotos ficam em armazenamento privado e só são abertas por
        quem tem acesso ao condomínio. O telefone aparece mascarado nas listagens e nos registros do sistema.
    </p>

    <h2>Seus direitos</h2>
    <p>
        Você pode pedir para ver, corrigir ou atualizar seus dados, saber com quem foram compartilhados
        e pedir a exclusão do que não for mais necessário (art. 18 da LGPD).
    </p>

    <h2>Como falar sobre seus dados</h2>
    <p>
        Fale com o síndico do seu condomínio, que é o canal para qualquer pedido sobre os seus dados.
        Se precisar, o condomínio aciona o Condominus.
    </p>
</main>
</body>
</html>
