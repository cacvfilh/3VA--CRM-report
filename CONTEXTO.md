# Contexto do projeto - Painel Complementar CRM

## Objetivo

Aplicacao PHP para uso como painel complementar do CRM 3VA. O painel lista, filtra, contabiliza e exporta cards do CRM via API 3VA/flw.chat. O filtro de situacao separa Aberto, Ganho, Perdido e Arquivado nos paineis SALES; nos paineis MANAGEMENT ficam apenas Aberto e Arquivado, especialmente para paineis de vendas.

## Estrutura principal

- `index.php`: aplicacao principal, filtros, consumo da API, controle de acesso e exportacao PDF.
- `config.php`: configuracao local sensivel, ignorada pelo git.
- `config.example.php`: modelo publico de configuracao.
- `assets/logo-3va.png`: logo usada na aplicacao, quando necessario.
- `assets/logo-3va-pdf.jpg`: logo usada nos relatorios PDF com fundo branco.

## Configuracao da API

O token permanente da API deve ficar em `config.php`:

```php
'api_base_url' => 'https://api.wts.chat',
'api_token' => 'TOKEN_DA_API',
'request_timeout' => 30,
'api_max_retries' => 3,
'api_retry_delay_ms' => 500,
```

Endpoints usados:

- `GET /crm/v2/panel`
- `GET /crm/v2/panel/card`
- `GET /core/v1/agent`

O endpoint de agentes e usado para converter `responsibleUserId` em nome do atendente.

## Limite de requisicoes da API

Foi informado pelo usuario que a API aceita ate 5000 requisicoes por minuto. Essa informacao nao foi confirmada nas paginas publicas da documentacao consultadas durante o desenvolvimento; registrar para validar em documentacao oficial/contrato do 3VA antes do manual final.

Tratamento implementado:

- chamadas para API sao feitas de forma sequencial;
- listagem de cards usa paginacao com `PageSize=100`;
- ao receber HTTP `429 Too Many Requests`, o painel tenta novamente com backoff exponencial;
- configuracoes:

```php
'api_max_retries' => 3,
'api_retry_delay_ms' => 500,
```

Com esses valores, as tentativas acontecem com pausas aproximadas de 500ms, 1000ms e 2000ms antes de exibir erro ao usuario.

## Controle de acesso

O acesso ao painel e controlado pelos parametros de empresa e usuario na URL.

Parametros principais:

```text
company_id
user_id
```

Aliases aceitos pelo codigo:

```text
companyId
company
userId
uid
```

Empresas, tokens e usuarios autorizados ficam em `config.php`:

```php
'companies' => [
    'UUID_DA_EMPRESA' => [
        'name' => 'Nome do cliente',
        'api_token' => 'TOKEN_DA_API_DA_EMPRESA',
        'authorized_user_ids' => [
            'UUID_DO_USUARIO_AUTORIZADO',
        ],
    ],
],
```

Pode haver mais de uma empresa e mais de um usuario autorizado por empresa.

```php
'companies' => [
    'empresa-1' => [
        'name' => 'Cliente 1',
        'api_token' => 'TOKEN_CLIENTE_1',
        'authorized_user_ids' => [
            'usuario-1',
            'usuario-2',
        ],
    ],
    'empresa-2' => [
        'name' => 'Cliente 2',
        'api_token' => 'TOKEN_CLIENTE_2',
        'authorized_user_ids' => [
            'usuario-3',
        ],
    ],
],
```

Exemplo de URL:

```text
https://dominio/painel/?company_id=UUID_DA_EMPRESA&user_id=e4f5ff7f-4cc4-4328-97b1-0d57dfd62c51
```

Com a configuracao preenchida:

- sem `company_id`: retorna HTTP `403`
- com empresa nao cadastrada: retorna HTTP `403`
- com usuario nao autorizado na empresa: retorna HTTP `403`
- com empresa e usuario autorizados: permite acesso

Em caso de bloqueio, a mensagem exibida e:

```text
Este modulo e opcional. Solicite ativacao a 3XA.
```

O `company_id` e o `user_id` sao preservados automaticamente nos filtros e exportacoes PDF.

## Filtros disponiveis

- Painel
- Etapa
- Busca textual
- Responsavel
- Incluir arquivados
- Criacao de/ate
- Atualizacao de/ate
- Vencimento de/ate
- Modelo do relatorio

Filtros de criacao e atualizacao sao enviados para a API. Filtro de vencimento e aplicado localmente sobre o campo `dueDate`.

## Relatorios PDF

Modelos disponiveis:

- Operacional
- Resumo executivo
- Produtividade por atendente
- Vencimentos e pendencias

Os PDFs incluem:

- logo 3VA com fundo branco
- filtros aplicados, incluindo múltiplas etiquetas pelos nomes
- metricas do periodo
- tabelas/contagens conforme o modelo
- contagem de cards por etiqueta na tela principal
- filtro de etiquetas usa regra OU: o card pode possuir qualquer etiqueta selecionada
- rodape em todas as paginas:

```text
3XA Solucao em Atendimento - https://3xa.app.br
```

Observacao: o texto exibido no requisito original foi `3XA Solução em Atendimento  - https://3xa.app.br`. O gerador PDF usa conversao de acentos para compatibilidade com fonte PDF simples.

Exportacao robusta:

- o botao de PDF cria um job com `export=start`;
- a tela consulta `export=status&job_id=...`;
- o servidor gera o PDF em `storage/export-jobs`;
- quando o status vira `ready`, a tela chama `export=download&job_id=...`;
- o overlay de carregamento fica visivel ate o PDF estar pronto.
- apos o download, o arquivo PDF e o JSON do job sao removidos.
- tambem existe limpeza automatica para temporarios com mais de 2 horas.

A pasta `storage/` e ignorada pelo git porque contem arquivos temporarios de relatorio.

## Interface

Titulo atual da aplicacao:

```text
Painel Complementar CRM
```

A aplicacao foi ajustada para combinar visualmente com o ambiente 3VA:

- fundo cinza claro
- areas brancas com bordas sutis
- botoes em roxo-azulado
- detalhe verde da marca em indicador
- layout responsivo para mobile

## Validacoes ja realizadas

- `index.php` sem erro de sintaxe no PHP 8.4.8.
- PDF gerado com `Content-Type: application/pdf`.
- PDF com assinatura `%PDF-1.4`.
- Controle de acesso testado:
  - sem `user_id`: `403`
  - com usuario autorizado: `200`


## Tipos de painel

A lista de paineis exibe o nome seguido do tipo amigavel no formato Nome - Tipo, por exemplo Comercial - Vendas e Implantação - Gestão. As opções Ganho e Perdido do filtro Situação aparecem somente para painéis do tipo SALES/Vendas.
