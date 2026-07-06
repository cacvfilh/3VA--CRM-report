# Migracao de Chat - Dashboard 3VA CRM Reports

Data: 2026-07-06
Repositorio GitHub: https://github.com/cacvfilh/3VA--CRM-report.git
Pasta local usada neste chat: C:\Users\carlos\Documents\Codex\Dashboard 3VA - CRM Reports

## Objetivo do projeto

Aplicacao PHP em arquivo unico para listar, contabilizar, filtrar e exportar cards dos paineis CRM do 3VA/flw.chat. O painel foi criado para ser acessado por link vindo de dentro do 3VA, recebendo UUID da empresa e UUID do usuario pela URL.

Exemplo de URL:

```text
https://3va.app.br/cards/?company_id=UUID_DA_EMPRESA&user_id=UUID_DO_USUARIO
```

## Arquivos principais

- `index.php`: aplicacao completa, chamadas aos endpoints, filtros, tela, PDF e fila de exportacao.
- `config.php`: configuracao sensivel local, ignorada pelo Git. Contem empresas, tokens e usuarios autorizados.
- `config.example.php`: modelo publico de configuracao.
- `README.md`: instrucoes resumidas de uso/setup.
- `CONTEXTO.md`: contexto detalhado para manual futuro.
- `assets/logo-3va.png`: logo usada como asset.
- `assets/logo-3va-pdf.jpg`: logo com fundo branco para PDF.

## Seguranca e acesso

- `config.php` nao deve ser publicado.
- `.gitignore` ignora `config.php`, logs do servidor, `storage/`, `tmp/` e `.agents/`.
- A autorizacao e feita por empresa e usuario:
  - `company_id` seleciona a empresa no `config.php`.
  - `user_id` precisa estar na lista `authorized_user_ids` daquela empresa.
- Quando empresa ou usuario nao tem permissao, a mensagem exibida e:

```text
Este modulo e opcional. Solicite ativacao a 3XA.
```

## Multiempresa

O `config.php` deve conter multiplas empresas neste formato:

```php
return [
    'api_base_url' => 'https://api.wts.chat',
    'request_timeout' => 30,
    'api_max_retries' => 3,
    'api_retry_delay_ms' => 500,
    'companies' => [
        'UUID_DA_EMPRESA' => [
            'name' => 'Nome do cliente',
            'api_token' => 'TOKEN_DA_EMPRESA',
            'authorized_user_ids' => [
                'UUID_DO_USUARIO_AUTORIZADO',
            ],
        ],
    ],
];
```

Nao colocar token real em arquivos versionados.

## Endpoints usados

- `GET https://api.wts.chat/crm/v2/panel`
- `GET https://api.wts.chat/crm/v2/panel/card`
- `GET https://api.wts.chat/core/v1/agent`

A listagem de paineis usa CRM `v2` porque os paineis comerciais aparecem como tipo `SALES`.

## Tipos de painel

Os paineis possuem tipo retornado pela API:

- `SALES`: exibido como `Vendas`.
- `MANAGEMENT`: exibido como `Gestao`.

No seletor de painel, o nome aparece no formato:

```text
Comercial - Vendas
Implantacao - Gestao
```

O relatorio tambem usa esse mesmo formato nos filtros aplicados.

## Filtro Situacao

A regra atual e:

- Painel `SALES/Vendas`: mostra `Aberto`, `Ganho`, `Perdido`, `Arquivado`.
- Painel `MANAGEMENT/Gestao`: mostra apenas `Aberto` e `Arquivado`.

A interface usa `data-panel-type` no `<option>` do painel e JavaScript para esconder/exibir `Ganho` e `Perdido` imediatamente quando o usuario troca de painel.

## Filtros existentes

- Painel.
- Etapa.
- Busca textual.
- Responsavel.
- Etiquetas com selecao multipla.
- Situacao.
- Data de criacao inicial/final.
- Data de atualizacao inicial/final.
- Data de vencimento inicial/final.
- Modelo de relatorio.

Os horarios sao tratados conforme o fuso do navegador via `browser_timezone`.

## Etiquetas

- O filtro de etiquetas permite selecionar mais de uma etiqueta.
- A regra e inclusiva: o card entra se possuir qualquer uma das etiquetas selecionadas.
- A tela mostra `Cards por etiqueta`.
- Os PDFs mostram os filtros aplicados, incluindo etiquetas selecionadas.

## Relatorios PDF

Modelos implementados:

- Operacional.
- Resumo executivo.
- Produtividade por atendente.
- Vencimentos e pendencias.

O PDF usa fila simples em `storage/export-jobs`:

1. A tela inicia um job.
2. O servidor gera o PDF.
3. A tela consulta o status.
4. Quando pronto, baixa o PDF.
5. Apos download, os arquivos temporarios do job sao removidos.
6. Tambem existe limpeza automatica de jobs com mais de 2 horas.

A exportacao e bloqueada se os dados ainda nao foram carregados ou se os filtros mudaram sem clicar em Atualizar.

## Feedback de carregamento

Mensagem de overlay usada na coleta:

```text
Carregando informacoes...
Isso pode levar algum tempo conforme o volume de cards.
```

Para relatorio:

```text
Gerando relatorio...
Isso pode levar algum tempo conforme o volume de cards.
```

Nao mencionar API nas mensagens visiveis ao usuario final.

## Rate limit

A documentacao informa limite alto de requisicoes. A aplicacao trata HTTP `429 Too Many Requests` com retry e backoff exponencial, configuravel por:

```php
'api_max_retries' => 3,
'api_retry_delay_ms' => 500,
```

## Validacoes feitas neste chat

- PHP lint em `index.php` sem erros.
- Comercial localizado como painel `SALES`.
- Painel Comercial carrega cards.
- PDF do Comercial foi gerado com sucesso.
- Painel de Gestao esconde `Ganho` e `Perdido`.
- PDF em painel de Gestao continua funcionando.
- `config.php` nao foi enviado ao GitHub.
- Projeto publicado em `main` no repositorio GitHub informado.

## Cuidados para continuar

- Nao expor tokens reais em mensagens, commits ou arquivos versionados.
- Ao alterar filtros, manter a assinatura de filtros (`loaded_filter_signature`) coerente com o que o formulario envia.
- Ao mexer no PDF, renderizar/testar visualmente para evitar texto branco, pagina em branco ou sobreposicao.
- Ao mexer no layout mobile, testar largura pequena para evitar scroll horizontal.
- Quando publicar em servidor web, criar `config.php` no servidor manualmente ou por processo seguro, nunca pelo Git.
