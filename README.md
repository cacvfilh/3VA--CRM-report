# Painel CRM 3VA em PHP

Painel simples para listar e contabilizar cards do CRM do 3VA/flw.chat.

O painel permite filtrar a situação dos cards por Aberto, Ganho, Perdido e Arquivado nos paineis SALES; nos paineis MANAGEMENT ficam apenas Aberto e Arquivado, e exibe Ganho/Perdido somente em paineis de vendas, como Comercial. O painel permite selecionar uma ou mais etiquetas. A regra e inclusiva: o card e exibido quando possui qualquer etiqueta selecionada. A tela tambem contabiliza cards por etiqueta, e os PDFs registram os filtros aplicados com os nomes das etiquetas.

## Configuracao

1. Copie `config.example.php` para `config.php`.
2. Troque `Bearer-token-da-integracao-3VA` pelo token permanente gerado em `Ajustes > Integracoes > Integracao via API`.
3. Rode com o servidor embutido do PHP:

```powershell
php -S localhost:8080
```

Tambem e possivel configurar o token pela variavel de ambiente `FLWCHAT_API_TOKEN`.

## Controle de acesso

Informe as empresas, tokens e usuarios autorizados em `config.php`:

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

O painel exige os parametros `company_id` e `user_id` na URL:

```text
http://localhost:8080/?company_id=UUID_DA_EMPRESA&user_id=UUID_DO_USUARIO
```

Se a empresa ou usuario nao estiver autorizado, a tela exibe a mensagem de modulo opcional.

## Limite de requisicoes

O painel trata respostas `HTTP 429 Too Many Requests` com retry e backoff exponencial. Ajuste em `config.php` se necessario:

```php
'api_max_retries' => 3,
'api_retry_delay_ms' => 500,
```

## Exportacao PDF

A exportacao usa uma fila simples em arquivo:

1. A tela cria um job.
2. O servidor gera o PDF em `storage/export-jobs`.
3. A tela baixa o arquivo quando o status fica pronto.
4. Apos o download, os temporarios do job sao removidos.

A pasta `storage/` e temporaria e nao deve ser versionada. Tambem ha limpeza automatica de arquivos com mais de 2 horas.

## Endpoints usados

- `GET https://api.wts.chat/crm/v2/panel`
- `GET https://api.wts.chat/crm/v2/panel/card`

A API exige o header `Authorization: Bearer <token>`.


## Tipos de painel

A lista de paineis exibe o nome seguido do tipo amigavel no formato Nome - Tipo, por exemplo Comercial - Vendas e Implantação - Gestão. As opções Ganho e Perdido do filtro Situação aparecem somente para painéis do tipo SALES/Vendas.
