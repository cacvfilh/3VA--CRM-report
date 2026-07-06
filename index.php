<?php
declare(strict_types=1);

$config = [
    'api_base_url' => 'https://api.wts.chat',
    'api_token' => getenv('FLWCHAT_API_TOKEN') ?: '',
    'request_timeout' => 30,
    'api_max_retries' => 3,
    'api_retry_delay_ms' => 500,
    'authorized_user_ids' => [],
    'companies' => [],
];

$localConfigPath = __DIR__ . '/config.php';
if (is_file($localConfigPath)) {
    $localConfig = require $localConfigPath;
    if (is_array($localConfig)) {
        $config = array_replace($config, $localConfig);
    }
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function request_user_id(): string
{
    foreach (['user_id', 'userId', 'uid'] as $key) {
        if (isset($_GET[$key]) && trim((string) $_GET[$key]) !== '') {
            return trim((string) $_GET[$key]);
        }
    }

    return '';
}

function enforce_authorized_user(array $config): void
{
    $authorizedUsers = array_values(array_filter(array_map('strval', (array) ($config['authorized_user_ids'] ?? []))));
    if (count($authorizedUsers) === 0) {
        return;
    }

    $requestedUserId = request_user_id();
    if (!in_array($requestedUserId, $authorizedUsers, true)) {
        http_response_code(403);
        header('X-Robots-Tag: noindex, nofollow', true);
        echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Módulo opcional</title></head><body style="font-family:Segoe UI,Arial,sans-serif;background:#eef3f9;color:#1f2937;margin:0;padding:32px;"><div style="max-width:520px;margin:72px auto;background:#fff;border:1px solid #d4dce7;border-radius:8px;padding:28px;text-align:center;"><h1 style="font-size:24px;margin:0 0 10px;">Este módulo é opcional.</h1><p style="margin:0;color:#607089;font-size:16px;">Solicite ativação à 3XA.</p></div></body></html>';
        exit;
    }
}

enforce_authorized_user($config);

function request_company_id(): string
{
    foreach (['company_id', 'companyId', 'company'] as $key) {
        if (isset($_GET[$key]) && trim((string) $_GET[$key]) !== '') {
            return trim((string) $_GET[$key]);
        }
    }

    return '';
}

function show_optional_module_message(): void
{
    http_response_code(403);
    header('X-Robots-Tag: noindex, nofollow', true);
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Módulo opcional</title></head><body style="font-family:Segoe UI,Arial,sans-serif;background:#eef3f9;color:#1f2937;margin:0;padding:32px;"><div style="max-width:520px;margin:72px auto;background:#fff;border:1px solid #d4dce7;border-radius:8px;padding:28px;text-align:center;"><h1 style="font-size:24px;margin:0 0 10px;">Este módulo é opcional.</h1><p style="margin:0;color:#607089;font-size:16px;">Solicite ativação à 3XA.</p></div></body></html>';
    exit;
}

function apply_company_access_context(array $config): array
{
    $companies = (array) ($config['companies'] ?? []);
    if (count($companies) === 0) {
        return $config;
    }

    $companyId = request_company_id();
    if ($companyId === '' || !isset($companies[$companyId]) || !is_array($companies[$companyId])) {
        show_optional_module_message();
    }

    $company = $companies[$companyId];
    $apiToken = trim((string) ($company['api_token'] ?? ''));
    $authorizedUsers = array_values(array_filter(array_map('strval', (array) ($company['authorized_user_ids'] ?? []))));
    $requestedUserId = request_user_id();

    if ($apiToken === '' || $requestedUserId === '' || !in_array($requestedUserId, $authorizedUsers, true)) {
        show_optional_module_message();
    }

    $config['api_token'] = $apiToken;
    $config['active_company_id'] = $companyId;
    $config['active_company_name'] = (string) ($company['name'] ?? $companyId);
    $config['authorized_user_ids'] = $authorizedUsers;

    return $config;
}

$config = apply_company_access_context($config);

function build_query(array $params): string
{
    $pairs = [];

    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }

        foreach ((array) $value as $item) {
            if ($item === null || $item === '') {
                continue;
            }

            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $item);
        }
    }

    return implode('&', $pairs);
}

function api_get(array $config, string $path, array $query = []): array
{
    if (empty($config['api_token'])) {
        throw new RuntimeException('Configure o token em config.php ou na variável FLWCHAT_API_TOKEN.');
    }

    $url = rtrim((string) $config['api_base_url'], '/') . $path;
    $queryString = build_query($query);
    if ($queryString !== '') {
        $url .= '?' . $queryString;
    }

    $headers = [
        'Accept: application/json',
        'Authorization: Bearer ' . $config['api_token'],
    ];

    $maxAttempts = max(1, ((int) ($config['api_max_retries'] ?? 3)) + 1);
    $retryDelayMs = max(100, (int) ($config['api_retry_delay_ms'] ?? 500));
    $body = false;
    $status = 0;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => (int) $config['request_timeout'],
            ]);

            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            curl_close($curl);

            if ($body === false) {
                throw new RuntimeException('Falha de conexão com a API: ' . $error);
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers),
                    'timeout' => (int) $config['request_timeout'],
                    'ignore_errors' => true,
                ],
            ]);

            $body = file_get_contents($url, false, $context);
            $status = 0;
            foreach ($http_response_header ?? [] as $header) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $matches) === 1) {
                    $status = (int) $matches[1];
                    break;
                }
            }

            if ($body === false) {
                [$body, $status] = api_get_with_curl_binary($url, $headers, (int) $config['request_timeout']);
            }
        }

        if ($status !== 429 || $attempt === $maxAttempts) {
            break;
        }

        usleep($retryDelayMs * 1000);
        $retryDelayMs *= 2;
    }

    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('A API retornou uma resposta invalida.');
    }

    if ($status < 200 || $status >= 300) {
        $message = $decoded['message'] ?? $decoded['error'] ?? $decoded['title'] ?? 'Erro HTTP ' . $status;
        if ($status === 429) {
            $message = 'Limite de requisições excedido. Tente novamente em instantes.';
        }
        throw new RuntimeException((string) $message);
    }

    return $decoded;
}

function api_get_with_curl_binary(string $url, array $headers, int $timeout): array
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('Falha de conexão e proc_open está indisponível.');
    }

    $command = ['curl.exe', '-sS', '-L', '--max-time', (string) $timeout, '-w', "\n%{http_code}"];
    foreach ($headers as $header) {
        $command[] = '-H';
        $command[] = $header;
    }
    $command[] = $url;

    $pipes = [];
    $process = proc_open($command, [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('Falha ao iniciar curl.exe para consultar a API.');
    }

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || $output === false) {
        throw new RuntimeException('Falha de conexão: ' . trim((string) $error));
    }

    $output = (string) $output;
    $lastBreak = strrpos($output, "\n");
    if ($lastBreak === false) {
        throw new RuntimeException('A API retornou uma resposta invalida.');
    }

    $body = substr($output, 0, $lastBreak);
    $status = (int) trim(substr($output, $lastBreak + 1));

    return [$body, $status];
}

function response_items(array $response): array
{
    foreach (['items', 'data', 'results', 'value'] as $key) {
        if (isset($response[$key]) && is_array($response[$key])) {
            return array_is_list($response[$key]) ? $response[$key] : [];
        }
    }

    return array_is_list($response) ? $response : [];
}

function response_total(array $response, array $items): int
{
    foreach (['totalCount', 'total', 'count', 'recordCount', 'recordsTotal'] as $key) {
        if (isset($response[$key]) && is_numeric($response[$key])) {
            return (int) $response[$key];
        }
    }

    return count($items);
}

function get_field(array $item, array $paths, string $fallback = '-'): string
{
    foreach ($paths as $path) {
        $value = $item;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                continue 2;
            }
            $value = $value[$part];
        }

        if (is_scalar($value) && trim((string) $value) !== '') {
            return (string) $value;
        }
    }

    return $fallback;
}

function browser_timezone(array $filters = []): DateTimeZone
{
    $timezone = trim((string) ($filters['browser_timezone'] ?? $_GET['browser_timezone'] ?? ''));
    if ($timezone === '') {
        $timezone = 'UTC';
    }

    try {
        return new DateTimeZone($timezone);
    } catch (Throwable) {
        return new DateTimeZone('UTC');
    }
}

function date_to_api_datetime(string $date, bool $endOfDay = false, ?DateTimeZone $timezone = null): string
{
    if ($date === '') {
        return '';
    }

    $time = $endOfDay ? '23:59:59' : '00:00:00';
    $local = new DateTimeImmutable($date . ' ' . $time, $timezone ?? browser_timezone());

    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

function date_value_in_range(string $value, string $from, string $to, ?DateTimeZone $timezone = null): bool
{
    if ($value === '-') {
        return false;
    }

    $timezone = $timezone ?? browser_timezone();

    try {
        $date = new DateTimeImmutable($value);
        if ($from !== '') {
            $fromDate = new DateTimeImmutable($from . ' 00:00:00', $timezone);
            if ($date < $fromDate->setTimezone($date->getTimezone())) {
                return false;
            }
        }

        if ($to !== '') {
            $toDate = new DateTimeImmutable($to . ' 23:59:59', $timezone);
            if ($date > $toDate->setTimezone($date->getTimezone())) {
                return false;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return true;
}

function filter_cards_by_date_range(array $cards, array $paths, string $from, string $to, ?DateTimeZone $timezone = null): array
{
    if ($from === '' && $to === '') {
        return $cards;
    }

    return array_values(array_filter($cards, static function ($card) use ($paths, $from, $to, $timezone): bool {
        return is_array($card) && date_value_in_range(get_field($card, $paths), $from, $to, $timezone);
    }));
}

function normalize_id_list(mixed $value): array
{
    $values = is_array($value) ? $value : [$value];
    $ids = [];
    foreach ($values as $item) {
        $id = trim((string) $item);
        if ($id !== '' && $id !== '-') {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

function panel_is_sales(?array $panel): bool
{
    return is_array($panel) && strtoupper(get_field($panel, ['type', 'Type'], '')) === 'SALES';
}

function panel_type_label(?array $panel): string
{
    $type = is_array($panel) ? strtoupper(get_field($panel, ['type', 'Type'], '')) : '';
    return match ($type) {
        'SALES' => 'Vendas',
        'MANAGEMENT' => 'Gestão',
        default => $type !== '' && $type !== '-' ? $type : 'Sem tipo',
    };
}

function panel_display_name(?array $panel, string $fallback = '-'): string
{
    if (!is_array($panel)) {
        return $fallback;
    }

    $name = get_field($panel, ['title', 'name', 'Title', 'Name'], $fallback);
    return $name . ' - ' . panel_type_label($panel);
}

function find_panel_by_id(array $panels, string $panelId): ?array
{
    foreach ($panels as $panel) {
        if (is_array($panel) && get_field($panel, ['id', 'Id']) === $panelId) {
            return $panel;
        }
    }

    return null;
}

function status_filter_options(bool $includeSalesStatuses = true): array
{
    $options = [
        'OPEN' => 'Aberto',
    ];

    if ($includeSalesStatuses) {
        $options['WON'] = 'Ganho';
        $options['LOST'] = 'Perdido';
    }

    $options['ARCHIVED'] = 'Arquivado';

    return $options;
}

function normalize_status_list(mixed $value, bool $includeArchived = false, bool $includeSalesStatuses = true): array
{
    $allowed = status_filter_options($includeSalesStatuses);
    $values = is_array($value) ? $value : [$value];
    $statuses = [];

    foreach ($values as $item) {
        $status = strtoupper(trim((string) $item));
        if (isset($allowed[$status])) {
            $statuses[$status] = $status;
        }
    }

    if (count($statuses) === 0) {
        $statuses = ['OPEN' => 'OPEN'];
        if ($includeSalesStatuses) {
            $statuses['WON'] = 'WON';
            $statuses['LOST'] = 'LOST';
        }
        if ($includeArchived) {
            $statuses['ARCHIVED'] = 'ARCHIVED';
        }
        return array_values($statuses);
    }

    return array_values($statuses);
}

function status_filter_label(array $statuses, bool $includeSalesStatuses = true): string
{
    $options = status_filter_options($includeSalesStatuses);
    $labels = [];
    foreach ($statuses as $status) {
        $labels[] = $options[$status] ?? $status;
    }

    return count($labels) > 0 ? implode(', ', $labels) : 'Nenhuma';
}
function tag_catalog_from(mixed $source): array
{
    $catalog = [];
    $walk = static function (mixed $value, string $context = '') use (&$walk, &$catalog): void {
        if (!is_array($value)) {
            return;
        }

        $id = get_field($value, ['id', 'Id'], '');
        $name = get_field($value, ['title', 'name', 'Title', 'Name'], '');
        $looksLikeTag = preg_match('/tag|label|etiquet/i', $context) === 1;
        if ($id !== '' && $id !== '-' && $name !== '' && $name !== '-' && $looksLikeTag) {
            $catalog[$id] = [
                'id' => $id,
                'name' => $name,
                'color' => get_field($value, ['color', 'Color', 'hexColor', 'HexColor'], '#9bbcd4'),
            ];
        }

        foreach ($value as $key => $child) {
            $walk($child, $context . '.' . (string) $key);
        }
    };
    $walk($source);

    uasort($catalog, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
    return $catalog;
}

function card_tag_ids(array $card): array
{
    $ids = normalize_id_list($card['tagIds'] ?? $card['TagIds'] ?? []);
    foreach ((array) ($card['tags'] ?? $card['Tags'] ?? []) as $tag) {
        if (is_array($tag)) {
            $id = get_field($tag, ['id', 'Id'], '');
            if ($id !== '' && $id !== '-') {
                $ids[] = $id;
            }
        }
    }

    return array_values(array_unique($ids));
}

function filter_cards_by_tags(array $cards, array $selectedTagIds): array
{
    if (count($selectedTagIds) === 0) {
        return $cards;
    }

    return array_values(array_filter($cards, static function ($card) use ($selectedTagIds): bool {
        return is_array($card) && count(array_intersect(card_tag_ids($card), $selectedTagIds)) > 0;
    }));
}

function card_tag_names(array $card, array $tagNameById): array
{
    $names = [];
    foreach (card_tag_ids($card) as $tagId) {
        $names[] = $tagNameById[$tagId] ?? $tagId;
    }
    return array_values(array_unique($names));
}

function card_tag_label(array $card, array $tagNameById): string
{
    $names = card_tag_names($card, $tagNameById);
    return count($names) > 0 ? implode(', ', $names) : '-';
}

function count_by_tags(array $cards, array $tagNameById): array
{
    $counts = [];
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        foreach (card_tag_names($card, $tagNameById) as $name) {
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
    }
    arsort($counts);
    return $counts;
}

function fetch_all_cards(array $config, string $panelId, array $filters): array
{
    $cards = [];
    $total = 0;
    $page = 1;
    $pageSize = 100;

    do {
        $statuses = normalize_status_list($filters['statuses'] ?? [], ($filters['include_archived'] ?? 'false') === 'true');

        $response = api_get($config, '/crm/v2/panel/card', array_filter([
            'PanelId' => $panelId,
            'StepId' => $filters['step_id'] ?? '',
            'ResponsibleUserId' => $filters['responsible_user_id'] ?? '',
            'TextFilter' => $filters['text'] ?? '',
            'IncludeDetails' => ['PanelTitle', 'StepTitle', 'ResponsibleUser', 'Contacts', 'CustomFields', 'LostReason'],
            'Statuses' => $statuses,
            'CreatedAt.After' => date_to_api_datetime($filters['created_from'] ?? '', false, browser_timezone($filters)),
            'CreatedAt.Before' => date_to_api_datetime($filters['created_to'] ?? '', true, browser_timezone($filters)),
            'UpdatedAt.After' => date_to_api_datetime($filters['updated_from'] ?? '', false, browser_timezone($filters)),
            'UpdatedAt.Before' => date_to_api_datetime($filters['updated_to'] ?? '', true, browser_timezone($filters)),
            'PageNumber' => $page,
            'PageSize' => $pageSize,
            'OrderBy' => 'CreatedAt',
            'OrderDirection' => 'DESCENDING',
        ], static fn ($value) => $value !== null && $value !== ''));

        $items = response_items($response);
        $total = max($total, response_total($response, $items));
        $cards = array_merge($cards, $items);
        $page++;
    } while (count($items) === $pageSize && count($cards) < max($total, count($cards) + 1));

    return [$cards, max($total, count($cards))];
}
function fetch_all_panels(array $config): array
{
    $panels = [];
    $total = 0;
    $page = 1;
    $pageSize = 100;

    do {
        $response = api_get($config, '/crm/v2/panel', [
            'IncludeDetails' => ['Steps', 'Tags'],
            'PageNumber' => $page,
            'PageSize' => $pageSize,
            'OrderBy' => 'Title',
            'OrderDirection' => 'ASCENDING',
        ]);

        $items = response_items($response);
        $total = max($total, response_total($response, $items));
        $panels = array_merge($panels, $items);
        $page++;
    } while (count($items) === $pageSize && count($panels) < max($total, count($panels) + 1));

    return $panels;
}

function fetch_agents(array $config): array
{
    return response_items(api_get($config, '/core/v1/agent'));
}

function count_by(array $cards, array $paths): array
{
    $counts = [];

    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }

        $label = get_field($card, $paths, 'Sem informacao');
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    arsort($counts);
    return $counts;
}

function card_status_label(array $card): string
{
    $status = strtoupper(get_field($card, ['status', 'Status'], ''));
    if ($status !== '') {
        return match ($status) {
            'ARCHIVED' => 'Arquivado',
            'WON' => 'Ganho',
            'LOST' => 'Perdido',
            'OPEN' => 'Aberto',
            default => 'Ativo',
        };
    }

    $archived = strtolower(get_field($card, ['archived', 'isArchived', 'Archived', 'IsArchived'], 'false'));

    return in_array($archived, ['1', 'true', 'yes', 'sim'], true) ? 'Arquivado' : 'Ativo';
}
function count_by_status(array $cards): array
{
    $counts = [];
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }

        $label = card_status_label($card);
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }

    arsort($counts);
    return $counts;
}

function card_is_overdue(array $card): bool
{
    if (card_status_label($card) === 'Arquivado') {
        return false;
    }

    $dueDate = get_field($card, ['dueDate', 'DueDate']);
    if ($dueDate === '-') {
        return false;
    }

    try {
        return new DateTimeImmutable($dueDate) < new DateTimeImmutable('now', new DateTimeZone('UTC'));
    } catch (Throwable) {
        return false;
    }
}

function card_due_bucket(array $card, ?DateTimeZone $timezone = null): string
{
    $dueDate = get_field($card, ['dueDate', 'DueDate']);
    if ($dueDate === '-') {
        return 'Sem vencimento';
    }

    $timezone = $timezone ?? browser_timezone();

    try {
        $due = (new DateTimeImmutable($dueDate))->setTimezone($timezone)->format('Y-m-d');
        $today = (new DateTimeImmutable('today', $timezone))->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable('tomorrow', $timezone))->format('Y-m-d');
        $nextWeek = (new DateTimeImmutable('+7 days', $timezone))->format('Y-m-d');

        if ($due < $today) {
            return 'Vencidos';
        }
        if ($due === $today) {
            return 'Vencem hoje';
        }
        if ($due >= $tomorrow && $due <= $nextWeek) {
            return 'Próximos 7 dias';
        }
        return 'Futuros';
    } catch (Throwable) {
        return 'Sem vencimento';
    }
}

function short_date(string $value, ?DateTimeZone $timezone = null): string
{
    if ($value === '-' || $value === '') {
        return '-';
    }

    try {
        return (new DateTimeImmutable($value))->setTimezone($timezone ?? browser_timezone())->format('d/m/Y H:i');
    } catch (Throwable) {
        return $value;
    }
}

function display_datetime(string $value, ?DateTimeZone $timezone = null): string
{
    return short_date($value, $timezone);
}

function report_filter_label(array $filters, ?array $selectedPanel, array $steps, array $agentNameById): string
{
    $parts = [];
    $parts[] = 'Painel: ' . panel_display_name($selectedPanel);

    if ($filters['step_id'] !== '') {
        $stepName = $filters['step_id'];
        foreach ($steps as $step) {
            if (is_array($step) && get_field($step, ['id', 'Id']) === $filters['step_id']) {
                $stepName = get_field($step, ['title', 'name', 'Title', 'Name'], $stepName);
                break;
            }
        }
        $parts[] = 'Etapa: ' . $stepName;
    }

    if ($filters['responsible_user_id'] !== '') {
        $parts[] = 'Responsável: ' . ($agentNameById[$filters['responsible_user_id']] ?? $filters['responsible_user_id']);
    }

    if (count($filters['selected_tag_names'] ?? []) > 0) {
        $parts[] = 'Etiquetas: ' . implode(', ', $filters['selected_tag_names']);
    }

    foreach ([
        'created' => 'Criação',
        'updated' => 'Atualização',
        'due' => 'Vencimento',
    ] as $key => $label) {
        $from = $filters[$key . '_from'] ?? '';
        $to = $filters[$key . '_to'] ?? '';
        if ($from !== '' || $to !== '') {
            $parts[] = $label . ': ' . ($from !== '' ? $from : 'início') . ' até ' . ($to !== '' ? $to : 'hoje');
        }
    }

    if ($filters['text'] !== '') {
        $parts[] = 'Busca: ' . $filters['text'];
    }

    $parts[] = 'Situação: ' . status_filter_label((array) ($filters['statuses'] ?? []), panel_is_sales($selectedPanel));

    return implode(' | ', $parts);
}

function report_filter_lines(array $filters, ?array $selectedPanel, array $steps, array $agentNameById, int $maxLength = 125): array
{
    $parts = explode(' | ', report_filter_label($filters, $selectedPanel, $steps, $agentNameById));
    $lines = [];
    $line = '';
    foreach ($parts as $part) {
        $candidate = $line === '' ? $part : $line . ' | ' . $part;
        if ($line !== '' && strlen($candidate) > $maxLength) {
            $lines[] = $line;
            $line = $part;
        } else {
            $line = $candidate;
        }
    }
    if ($line !== '') {
        $lines[] = $line;
    }
    return $lines;
}

function pdf_filter_summary(SimplePdf $pdf, float $y, array $filters, ?array $selectedPanel, array $steps, array $agentNameById): float
{
    $pdf->text(32, $y, 'Filtros aplicados', 9, true);
    $y += 12;
    foreach (report_filter_lines($filters, $selectedPanel, $steps, $agentNameById) as $line) {
        $pdf->text(32, $y, $line, 8);
        $y += 11;
    }
    return $y + 8;
}

function pdf_clean_text(mixed $value, int $maxLength = 120): string
{
    $text = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';
    if (function_exists('mb_substr')) {
        $text = mb_substr($text, 0, $maxLength, 'UTF-8');
    } else {
        $text = substr($text, 0, $maxLength);
    }

    if (function_exists('iconv')) {
        $converted = iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $text);
        if ($converted !== false) {
            $text = $converted;
        }
    }

    return preg_replace('/[^\x09\x0A\x0D\x20-\xFF]/', '', $text) ?? '';
}

function pdf_escape(string $text): string
{
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

final class SimplePdf
{
    private array $pages = [];
    private string $content = '';
    private float $width = 842;
    private float $height = 595;
    private ?array $image = null;

    public function addPage(): void
    {
        if ($this->content !== '') {
            $this->pages[] = $this->content;
        }
        $this->content = '';
    }

    public function text(float $x, float $y, string $text, int $size = 9, bool $bold = false): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->content .= sprintf(
            "0 0 0 rg BT /%s %d Tf %.2F %.2F Td (%s) Tj ET\n",
            $font,
            $size,
            $x,
            $this->height - $y,
            pdf_escape(pdf_clean_text($text))
        );
    }

    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->content .= sprintf(
            "0.78 0.82 0.88 RG %.2F %.2F m %.2F %.2F l S\n",
            $x1,
            $this->height - $y1,
            $x2,
            $this->height - $y2
        );
    }

    public function rect(float $x, float $y, float $w, float $h, string $color = '0.95 0.97 0.99'): void
    {
        $this->content .= sprintf(
            "%s rg %.2F %.2F %.2F %.2F re f\n",
            $color,
            $x,
            $this->height - $y - $h,
            $w,
            $h
        );
    }

    public function jpegImage(string $path, float $x, float $y, float $w, float $h): void
    {
        if (!is_file($path)) {
            return;
        }

        if ($this->image === null) {
            $size = getimagesize($path);
            if (!is_array($size)) {
                return;
            }

            $this->image = [
                'path' => $path,
                'width' => (int) $size[0],
                'height' => (int) $size[1],
                'data' => file_get_contents($path),
            ];
        }

        $this->content .= sprintf(
            "q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q\n",
            $w,
            $h,
            $x,
            $this->height - $y - $h
        );
    }

    public function output(): string
    {
        if ($this->content !== '') {
            $this->pages[] = $this->content;
            $this->content = '';
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $objectId = 5;
        $imageObjectId = null;

        if ($this->image !== null && is_string($this->image['data'])) {
            $imageObjectId = $objectId++;
            $objects[$imageObjectId] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $this->image['width'],
                $this->image['height'],
                strlen($this->image['data']),
                $this->image['data']
            );
        }

        foreach ($this->pages as $pageContent) {
            $pageId = $objectId++;
            $contentId = $objectId++;
            $kids[] = $pageId . ' 0 R';
            $xObjects = $imageObjectId === null ? '' : sprintf(' /XObject << /Im1 %d 0 R >>', $imageObjectId);
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0F %.0F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
                $this->width,
                $this->height,
                $xObjects,
                $contentId
            );
            $pageContent .= $this->footerContent();
            $objects[$contentId] = "<< /Length " . strlen($pageContent) . " >>\nstream\n" . $pageContent . "endstream";
        }

        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";

        return $pdf;
    }

    private function footerContent(): string
    {
        $text = pdf_escape(pdf_clean_text('3XA Solução em Atendimento  - https://3xa.app.br'));

        return "0.78 0.82 0.88 RG 32.00 28.00 m 810.00 28.00 l S\n"
            . "0 0 0 rg BT /F1 8 Tf 310.00 15.00 Td (" . $text . ") Tj ET\n";
    }
}

function pdf_table_row(SimplePdf $pdf, float $y, array $columns, array $widths, bool $header = false): void
{
    $x = 32;
    $fontSize = $header ? 8 : 7;
    foreach ($columns as $index => $value) {
        $width = (float) ($widths[$index] ?? 80);
        $text = trim((string) $value);
        $maxChars = max(4, (int) floor(($width - 5) / ($fontSize * 0.54)));
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length > $maxChars) {
            $text = function_exists('mb_substr')
                ? mb_substr($text, 0, max(1, $maxChars - 3), 'UTF-8') . '...'
                : substr($text, 0, max(1, $maxChars - 3)) . '...';
        }
        $pdf->text($x, $y, $text, $fontSize, $header);
        $x += $width;
    }
}

function output_pdf_download(SimplePdf $pdf, string $slug): void
{
    global $capturePdfOutput, $capturedPdfOutput;

    $content = $pdf->output();
    if (!empty($capturePdfOutput)) {
        $capturedPdfOutput = $content;
        return;
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="relatorio-crm-3va-' . $slug . '-' . date('Ymd-His') . '.pdf"');
    header('Cache-Control: no-store');
    echo $content;
}

function output_pdf_report(
    array $cards,
    int $reportedTotal,
    array $filters,
    ?array $selectedPanel,
    array $steps,
    array $agentNameById,
    array $stepCounts,
    array $responsibleCounts,
    array $statusCounts
): void {
    $pdf = new SimplePdf();
    $pdf->jpegImage(__DIR__ . '/assets/logo-3va-pdf.jpg', 32, 20, 54, 54);
    $y = 38;
    $pdf->text(98, $y, 'Relatório operacional CRM 3VA', 18, true);
    $pdf->text(640, $y, 'Gerado em ' . date('d/m/Y H:i'), 8);
    $y = pdf_filter_summary($pdf, 82, $filters, $selectedPanel, $steps, $agentNameById);

    $metrics = [
        ['Cards carregados', count($cards)],
        ['Total apos filtros', $reportedTotal],
        ['Etapas com cards', count($stepCounts)],
        ['Responsaveis', count($responsibleCounts)],
    ];
    $x = 32;
    foreach ($metrics as [$label, $value]) {
        $pdf->rect($x, $y, 180, 44);
        $pdf->text($x + 10, $y + 16, $label, 8);
        $pdf->text($x + 10, $y + 34, (string) $value, 18, true);
        $x += 194;
    }
    $y += 66;

    $tagCounts = count_by_tags($cards, (array) ($filters['tag_name_by_id'] ?? []));
    foreach ([
        'Cards por etapa' => $stepCounts,
        'Cards por responsável' => $responsibleCounts,
        'Cards por status' => $statusCounts,
        'Cards por etiqueta' => $tagCounts,
    ] as $title => $counts) {
        $pdf->text(32, $y, $title, 11, true);
        $y += 14;
        $shown = 0;
        foreach ($counts as $label => $count) {
            $pdf->text(42, $y, $label . ': ' . $count, 8);
            $y += 11;
            $shown++;
            if ($shown >= 8) {
                break;
            }
        }
        $y += 8;
    }

    if ($y > 470) {
        $pdf->addPage();
        $y = 32;
    }
    $pdf->text(32, $y, 'Cards filtrados', 16, true);
    $y += 20;
    $widths = [54, 92, 96, 78, 108, 78, 78, 78, 64];
    $headers = ['Chave', 'Card', 'Etapa', 'Responsável', 'Etiquetas', 'Criado', 'Atualizado', 'Vencimento', 'Status'];
    pdf_table_row($pdf, $y, $headers, $widths, true);
    $y += 10;
    $pdf->line(32, $y, 810, $y);
    $y += 12;

    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }

        if ($y > 560) {
            $pdf->addPage();
            $y = 32;
            pdf_table_row($pdf, $y, $headers, $widths, true);
            $y += 10;
            $pdf->line(32, $y, 810, $y);
            $y += 12;
        }

        pdf_table_row($pdf, $y, [
            get_field($card, ['key', 'Key', 'number', 'Number']),
            get_field($card, ['title', 'name', 'Title', 'Name', 'id', 'Id']),
            get_field($card, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'stepId', 'StepId']),
            get_field($card, ['resolvedResponsibleName', 'responsibleUserId', 'ResponsibleUserId']),
            card_tag_label($card, (array) ($filters['tag_name_by_id'] ?? [])),
            short_date(get_field($card, ['createdAt', 'CreatedAt']), browser_timezone($filters)),
            short_date(get_field($card, ['updatedAt', 'UpdatedAt']), browser_timezone($filters)),
            short_date(get_field($card, ['dueDate', 'DueDate']), browser_timezone($filters)),
            card_status_label($card),
        ], $widths);
        $y += 13;
    }

    output_pdf_download($pdf, 'operacional');
}

function output_pdf_executive_report(
    array $cards,
    int $reportedTotal,
    array $filters,
    ?array $selectedPanel,
    array $steps,
    array $agentNameById,
    array $stepCounts,
    array $responsibleCounts,
    array $statusCounts
): void {
    $overdue = array_values(array_filter($cards, static fn ($card): bool => is_array($card) && card_is_overdue($card)));
    $dueBuckets = count_by_due_bucket($cards, browser_timezone($filters));
    $pdf = new SimplePdf();
    $pdf->jpegImage(__DIR__ . '/assets/logo-3va-pdf.jpg', 32, 20, 54, 54);
    $y = 38;
    $pdf->text(98, $y, 'Resumo executivo CRM 3VA', 20, true);
    $pdf->text(640, $y, 'Gerado em ' . date('d/m/Y H:i'), 8);
    $y = pdf_filter_summary($pdf, 82, $filters, $selectedPanel, $steps, $agentNameById);

    $metrics = [
        ['Cards', count($cards)],
        ['Total apos filtros', $reportedTotal],
        ['Vencidos', count($overdue)],
        ['Responsaveis', count($responsibleCounts)],
    ];
    $x = 32;
    foreach ($metrics as [$label, $value]) {
        $pdf->rect($x, $y, 180, 52);
        $pdf->text($x + 10, $y + 18, $label, 9);
        $pdf->text($x + 10, $y + 42, (string) $value, 22, true);
        $x += 194;
    }
    $y += 78;

    $tagCounts = count_by_tags($cards, (array) ($filters['tag_name_by_id'] ?? []));
    foreach ([
        'Distribuicao por etapa' => $stepCounts,
        'Distribuição por atendente' => $responsibleCounts,
        'Situacao' => $statusCounts,
        'Vencimentos' => $dueBuckets,
        'Cards por etiqueta' => $tagCounts,
    ] as $title => $counts) {
        $pdf->text(32, $y, $title, 12, true);
        $y += 16;
        $shown = 0;
        foreach ($counts as $label => $count) {
            $pdf->text(46, $y, $label . ': ' . $count, 9);
            $y += 13;
            $shown++;
            if ($shown >= 7) {
                break;
            }
        }
        $y += 10;
        if ($y > 540) {
            $pdf->addPage();
            $y = 34;
        }
    }

    output_pdf_download($pdf, 'executivo');
}

function output_pdf_productivity_report(
    array $cards,
    int $reportedTotal,
    array $filters,
    ?array $selectedPanel,
    array $steps,
    array $agentNameById
): void {
    $rows = [];
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }

        $name = get_field($card, ['resolvedResponsibleName', 'responsibleUserId', 'ResponsibleUserId'], 'Sem informacao');
        if (!isset($rows[$name])) {
            $rows[$name] = [
                'total' => 0,
                'overdue' => 0,
                'archived' => 0,
                'steps' => [],
                'lastUpdate' => '-',
            ];
        }

        $rows[$name]['total']++;
        if (card_is_overdue($card)) {
            $rows[$name]['overdue']++;
        }
        if (card_status_label($card) === 'Arquivado') {
            $rows[$name]['archived']++;
        }

        $step = get_field($card, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'stepId', 'StepId'], 'Sem etapa');
        $rows[$name]['steps'][$step] = ($rows[$name]['steps'][$step] ?? 0) + 1;

        $updatedAt = get_field($card, ['updatedAt', 'UpdatedAt']);
        if ($updatedAt !== '-' && ($rows[$name]['lastUpdate'] === '-' || $updatedAt > $rows[$name]['lastUpdate'])) {
            $rows[$name]['lastUpdate'] = $updatedAt;
        }
    }

    uasort($rows, static fn ($a, $b): int => $b['total'] <=> $a['total']);

    $pdf = new SimplePdf();
    $pdf->jpegImage(__DIR__ . '/assets/logo-3va-pdf.jpg', 32, 20, 54, 54);
    $y = 38;
    $pdf->text(98, $y, 'Produtividade por atendente', 18, true);
    $pdf->text(640, $y, 'Gerado em ' . date('d/m/Y H:i'), 8);
    $y = pdf_filter_summary($pdf, 82, $filters, $selectedPanel, $steps, $agentNameById);
    $pdf->text(32, $y, 'Total de cards analisados: ' . count($cards) . ' | Total apos filtros: ' . $reportedTotal, 10, true);
    $y += 24;

    $widths = [190, 70, 70, 80, 210, 120];
    pdf_table_row($pdf, $y, ['Atendente', 'Cards', 'Vencidos', 'Arquivados', 'Principal etapa', 'Última atualização'], $widths, true);
    $y += 10;
    $pdf->line(32, $y, 810, $y);
    $y += 12;

    foreach ($rows as $name => $row) {
        if ($y > 560) {
            $pdf->addPage();
            $y = 32;
            pdf_table_row($pdf, $y, ['Atendente', 'Cards', 'Vencidos', 'Arquivados', 'Principal etapa', 'Última atualização'], $widths, true);
            $y += 18;
        }
        arsort($row['steps']);
        $topStep = array_key_first($row['steps']) ?: '-';
        pdf_table_row($pdf, $y, [
            $name,
            (string) $row['total'],
            (string) $row['overdue'],
            (string) $row['archived'],
            $topStep,
            short_date($row['lastUpdate'], browser_timezone($filters)),
        ], $widths);
        $y += 14;
    }

    output_pdf_download($pdf, 'produtividade');
}

function count_by_due_bucket(array $cards, ?DateTimeZone $timezone = null): array
{
    $counts = [
        'Vencidos' => 0,
        'Vencem hoje' => 0,
        'Próximos 7 dias' => 0,
        'Futuros' => 0,
        'Sem vencimento' => 0,
    ];

    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        $bucket = card_due_bucket($card, $timezone);
        $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
    }

    return array_filter($counts, static fn ($count): bool => $count > 0);
}

function output_pdf_due_report(
    array $cards,
    array $filters,
    ?array $selectedPanel,
    array $steps,
    array $agentNameById
): void {
    usort($cards, static function ($a, $b): int {
        if (!is_array($a) || !is_array($b)) {
            return 0;
        }
        return strcmp(get_field($a, ['dueDate', 'DueDate'], '9999'), get_field($b, ['dueDate', 'DueDate'], '9999'));
    });

    $buckets = count_by_due_bucket($cards, browser_timezone($filters));
    $pdf = new SimplePdf();
    $pdf->jpegImage(__DIR__ . '/assets/logo-3va-pdf.jpg', 32, 20, 54, 54);
    $y = 38;
    $pdf->text(98, $y, 'Relatório de vencimentos e pendências', 18, true);
    $pdf->text(640, $y, 'Gerado em ' . date('d/m/Y H:i'), 8);
    $y = pdf_filter_summary($pdf, 82, $filters, $selectedPanel, $steps, $agentNameById);

    $x = 32;
    foreach ($buckets as $label => $count) {
        $pdf->rect($x, $y, 142, 44);
        $pdf->text($x + 8, $y + 16, $label, 8);
        $pdf->text($x + 8, $y + 34, (string) $count, 18, true);
        $x += 154;
    }
    $y += 66;

    $widths = [52, 92, 92, 76, 108, 76, 76, 82, 64];
    $headers = ['Chave', 'Card', 'Etapa', 'Responsável', 'Etiquetas', 'Criado', 'Atualizado', 'Vencimento', 'Situação'];
    pdf_table_row($pdf, $y, $headers, $widths, true);
    $y += 10;
    $pdf->line(32, $y, 810, $y);
    $y += 12;

    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        if ($y > 560) {
            $pdf->addPage();
            $y = 32;
            pdf_table_row($pdf, $y, $headers, $widths, true);
            $y += 18;
        }

        pdf_table_row($pdf, $y, [
            get_field($card, ['key', 'Key', 'number', 'Number']),
            get_field($card, ['title', 'name', 'Title', 'Name', 'id', 'Id']),
            get_field($card, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'stepId', 'StepId']),
            get_field($card, ['resolvedResponsibleName', 'responsibleUserId', 'ResponsibleUserId']),
            card_tag_label($card, (array) ($filters['tag_name_by_id'] ?? [])),
            short_date(get_field($card, ['createdAt', 'CreatedAt']), browser_timezone($filters)),
            short_date(get_field($card, ['updatedAt', 'UpdatedAt']), browser_timezone($filters)),
            short_date(get_field($card, ['dueDate', 'DueDate']), browser_timezone($filters)),
            card_due_bucket($card, browser_timezone($filters)),
        ], $widths);
        $y += 13;
    }

    output_pdf_download($pdf, 'vencimentos');
}

function output_pdf_report_by_model(
    string $model,
    array $cards,
    int $reportedTotal,
    array $filters,
    ?array $selectedPanel,
    array $steps,
    array $agentNameById,
    array $stepCounts,
    array $responsibleCounts,
    array $statusCounts
): void {
    if ($model === 'executive') {
        output_pdf_executive_report($cards, $reportedTotal, $filters, $selectedPanel, $steps, $agentNameById, $stepCounts, $responsibleCounts, $statusCounts);
        return;
    }

    if ($model === 'productivity') {
        output_pdf_productivity_report($cards, $reportedTotal, $filters, $selectedPanel, $steps, $agentNameById);
        return;
    }

    if ($model === 'due') {
        output_pdf_due_report($cards, $filters, $selectedPanel, $steps, $agentNameById);
        return;
    }

    output_pdf_report($cards, $reportedTotal, $filters, $selectedPanel, $steps, $agentNameById, $stepCounts, $responsibleCounts, $statusCounts);
}

function filters_from_params(array $params): array
{
    return [
        'step_id' => trim((string) ($params['step_id'] ?? '')),
        'responsible_user_id' => trim((string) ($params['responsible_user_id'] ?? '')),
        'tag_ids' => normalize_id_list($params['tag_ids'] ?? []),
        'text' => trim((string) ($params['text'] ?? '')),
        'statuses' => normalize_status_list($params['statuses'] ?? [], isset($params['include_archived'])),
        'include_archived' => in_array('ARCHIVED', normalize_status_list($params['statuses'] ?? [], isset($params['include_archived'])), true) ? 'true' : 'false',
        'created_from' => trim((string) ($params['created_from'] ?? '')),
        'created_to' => trim((string) ($params['created_to'] ?? '')),
        'updated_from' => trim((string) ($params['updated_from'] ?? '')),
        'updated_to' => trim((string) ($params['updated_to'] ?? '')),
        'due_from' => trim((string) ($params['due_from'] ?? '')),
        'due_to' => trim((string) ($params['due_to'] ?? '')),
        'report_model' => trim((string) ($params['report_model'] ?? 'operational')),
        'browser_timezone' => trim((string) ($params['browser_timezone'] ?? '')),
    ];
}

function report_filter_signature(array $params): string
{
    $filters = filters_from_params($params);
    unset($filters['report_model']);

    $payload = [
        'company_id' => trim((string) ($params['company_id'] ?? $params['companyId'] ?? $params['company'] ?? '')),
        'panel_id' => trim((string) ($params['panel_id'] ?? '')),
        'filters' => $filters,
    ];

    return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function build_report_context(array $config, array $params): array
{
    $selectedPanelId = trim((string) ($params['panel_id'] ?? ''));
    $filters = filters_from_params($params);
    $browserTimezone = browser_timezone($filters);

    $panels = fetch_all_panels($config);

    $agents = fetch_agents($config);
    $tagCatalog = tag_catalog_from($panels);
    $tagNameById = array_column($tagCatalog, 'name', 'id');

    if ($selectedPanelId === '' && count($panels) > 0 && is_array($panels[0])) {
        $selectedPanelId = get_field($panels[0], ['id', 'Id']);
    }

    $selectedPanel = find_panel_by_id($panels, $selectedPanelId);
    $filters['statuses'] = normalize_status_list(
        $filters['statuses'] ?? [],
        ($filters['include_archived'] ?? 'false') === 'true',
        panel_is_sales($selectedPanel)
    );
    $filters['include_archived'] = in_array('ARCHIVED', $filters['statuses'], true) ? 'true' : 'false';

    $cards = [];
    $reportedTotal = 0;
    if ($selectedPanelId !== '' && $selectedPanelId !== '-') {
        [$cards, $reportedTotal] = fetch_all_cards($config, $selectedPanelId, $filters);
        $cards = filter_cards_by_date_range($cards, ['dueDate', 'DueDate'], $filters['due_from'], $filters['due_to'], $browserTimezone);
        $tagCatalog = array_replace($tagCatalog, tag_catalog_from($cards));
        $tagNameById = array_column($tagCatalog, 'name', 'id');
        $cards = filter_cards_by_tags($cards, $filters['tag_ids']);
        if ($filters['due_from'] !== '' || $filters['due_to'] !== '' || count($filters['tag_ids']) > 0) {
            $reportedTotal = count($cards);
        }
    }

    $steps = is_array($selectedPanel['steps'] ?? null) ? $selectedPanel['steps'] : ($selectedPanel['Steps'] ?? []);
    $agentNameById = [];
    foreach ($agents as $agent) {
        if (!is_array($agent)) {
            continue;
        }

        $agentName = get_field($agent, ['name', 'shortName', 'Name', 'email'], 'Sem nome');
        foreach (['id', 'Id', 'userId', 'UserId'] as $idPath) {
            $agentId = get_field($agent, [$idPath]);
            if ($agentId !== '-') {
                $agentNameById[$agentId] = $agentName;
            }
        }
    }

    $stepNameById = [];
    if (is_array($steps)) {
        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }

            $stepId = get_field($step, ['id', 'Id']);
            if ($stepId !== '-') {
                $stepNameById[$stepId] = get_field($step, ['title', 'name', 'Title', 'Name'], $stepId);
            }
        }
    }

    foreach ($cards as &$card) {
        if (!is_array($card)) {
            continue;
        }

        $stepId = get_field($card, ['stepId', 'StepId']);
        if ($stepId !== '-' && isset($stepNameById[$stepId])) {
            $card['resolvedStepTitle'] = $stepNameById[$stepId];
        }

        $responsibleUserId = get_field($card, ['responsibleUserId', 'ResponsibleUserId']);
        if ($responsibleUserId !== '-' && isset($agentNameById[$responsibleUserId])) {
            $card['resolvedResponsibleName'] = $agentNameById[$responsibleUserId];
        }
    }
    unset($card);

    $filters['selected_tag_names'] = array_values(array_map(
        static fn (string $tagId): string => $tagNameById[$tagId] ?? $tagId,
        $filters['tag_ids']
    ));
    $filters['tag_name_by_id'] = $tagNameById;

    return [
        'cards' => $cards,
        'reportedTotal' => $reportedTotal,
        'filters' => $filters,
        'selectedPanel' => $selectedPanel,
        'steps' => is_array($steps) ? $steps : [],
        'agentNameById' => $agentNameById,
        'tagNameById' => $tagNameById,
        'stepCounts' => count_by($cards, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'step.title', 'step.name', 'step.Title', 'Step.Title', 'stepId', 'StepId']),
        'responsibleCounts' => count_by($cards, ['resolvedResponsibleName', 'responsibleUser.name', 'responsibleUser.fullName', 'ResponsibleUser.Name', 'user.name', 'responsibleUserId', 'ResponsibleUserId']),
        'statusCounts' => count_by_status($cards),
        'tagCounts' => count_by_tags($cards, $tagNameById),
    ];
}

function render_pdf_report_content(array $context): string
{
    global $capturePdfOutput, $capturedPdfOutput;

    $capturePdfOutput = true;
    $capturedPdfOutput = '';
    output_pdf_report_by_model(
        $context['filters']['report_model'],
        $context['cards'],
        $context['reportedTotal'],
        $context['filters'],
        $context['selectedPanel'],
        $context['steps'],
        $context['agentNameById'],
        $context['stepCounts'],
        $context['responsibleCounts'],
        $context['statusCounts']
    );
    $capturePdfOutput = false;

    return (string) $capturedPdfOutput;
}

function export_jobs_dir(): string
{
    $dir = __DIR__ . '/storage/export-jobs';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    return $dir;
}

function cleanup_export_jobs(int $ttlSeconds = 7200): void
{
    $dir = export_jobs_dir();
    $now = time();

    foreach (glob($dir . '/*.{json,pdf}', GLOB_BRACE) ?: [] as $file) {
        if (!is_file($file)) {
            continue;
        }

        $modifiedAt = filemtime($file);
        if ($modifiedAt !== false && ($now - $modifiedAt) > $ttlSeconds) {
            @unlink($file);
        }
    }
}

function export_job_path(string $jobId): string
{
    return export_jobs_dir() . '/' . $jobId . '.json';
}

function export_pdf_path(string $jobId): string
{
    return export_jobs_dir() . '/' . $jobId . '.pdf';
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_export_job(string $jobId): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $jobId)) {
        json_response(['status' => 'error', 'message' => 'Job inválido.'], 400);
    }

    $path = export_job_path($jobId);
    if (!is_file($path)) {
        json_response(['status' => 'error', 'message' => 'Relatório não encontrado.'], 404);
    }

    $job = json_decode((string) file_get_contents($path), true);
    if (!is_array($job)) {
        json_response(['status' => 'error', 'message' => 'Relatório inválido.'], 500);
    }

    return $job;
}

function write_export_job(string $jobId, array $job): void
{
    file_put_contents(export_job_path($jobId), json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function handle_export_job_request(array $config): void
{
    $exportAction = (string) ($_GET['export'] ?? '');
    if (!in_array($exportAction, ['start', 'status', 'download'], true)) {
        return;
    }

    cleanup_export_jobs();

    if ($exportAction === 'start') {
        $params = $_GET;
        unset($params['export'], $params['job_id']);
        if (!isset($params['load'])) {
            json_response(['status' => 'error', 'message' => 'Carregue as informações antes de gerar o relatório.'], 400);
        }

        $loadedSignature = trim((string) ($params['loaded_filter_signature'] ?? ''));
        if ($loadedSignature === '' || !hash_equals($loadedSignature, report_filter_signature($params))) {
            json_response(['status' => 'error', 'message' => 'Atualize as informações antes de gerar o relatório.'], 400);
        }

        $jobId = bin2hex(random_bytes(16));
        write_export_job($jobId, [
            'status' => 'pending',
            'created_at' => date(DATE_ATOM),
            'params' => $params,
        ]);
        json_response(['status' => 'pending', 'job_id' => $jobId]);
    }

    $jobId = (string) ($_GET['job_id'] ?? '');
    $job = read_export_job($jobId);

    if ($exportAction === 'download') {
        $file = export_pdf_path($jobId);
        if (($job['status'] ?? '') !== 'ready' || !is_file($file)) {
            http_response_code(404);
            echo 'Relatório não está pronto.';
            exit;
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . ($job['filename'] ?? 'relatorio-crm-3va.pdf') . '"');
        header('Cache-Control: no-store');
        readfile($file);
        @unlink($file);
        @unlink(export_job_path($jobId));
        exit;
    }

    if (($job['status'] ?? '') === 'ready') {
        json_response([
            'status' => 'ready',
            'download_url' => '?export=download&job_id=' . $jobId,
        ]);
    }

    if (($job['status'] ?? '') === 'error') {
        json_response([
            'status' => 'error',
            'message' => $job['message'] ?? 'Falha ao gerar relatório.',
        ], 500);
    }

    try {
        $job['status'] = 'processing';
        $job['started_at'] = date(DATE_ATOM);
        write_export_job($jobId, $job);

        $context = build_report_context($config, $job['params'] ?? []);
        $pdfContent = render_pdf_report_content($context);
        file_put_contents(export_pdf_path($jobId), $pdfContent);

        $slug = preg_replace('/[^a-z0-9-]+/', '-', (string) ($context['filters']['report_model'] ?? 'operational'));
        $job['status'] = 'ready';
        $job['finished_at'] = date(DATE_ATOM);
        $job['filename'] = 'relatorio-crm-3va-' . trim((string) $slug, '-') . '-' . date('Ymd-His') . '.pdf';
        write_export_job($jobId, $job);

        json_response([
            'status' => 'ready',
            'download_url' => '?export=download&job_id=' . $jobId,
        ]);
    } catch (Throwable $exception) {
        $job['status'] = 'error';
        $job['message'] = $exception->getMessage();
        $job['finished_at'] = date(DATE_ATOM);
        write_export_job($jobId, $job);
        json_response(['status' => 'error', 'message' => $exception->getMessage()], 500);
    }
}

handle_export_job_request($config);

$selectedPanelId = trim((string) ($_GET['panel_id'] ?? ''));
$shouldLoadCards = isset($_GET['load']) || (($_GET['export'] ?? '') === 'pdf');
$filters = [
    'step_id' => trim((string) ($_GET['step_id'] ?? '')),
    'responsible_user_id' => trim((string) ($_GET['responsible_user_id'] ?? '')),
    'tag_ids' => normalize_id_list($_GET['tag_ids'] ?? []),
    'text' => trim((string) ($_GET['text'] ?? '')),
    'statuses' => normalize_status_list($_GET['statuses'] ?? [], isset($_GET['include_archived'])),
    'include_archived' => in_array('ARCHIVED', normalize_status_list($_GET['statuses'] ?? [], isset($_GET['include_archived'])), true) ? 'true' : 'false',
    'created_from' => trim((string) ($_GET['created_from'] ?? '')),
    'created_to' => trim((string) ($_GET['created_to'] ?? '')),
    'updated_from' => trim((string) ($_GET['updated_from'] ?? '')),
    'updated_to' => trim((string) ($_GET['updated_to'] ?? '')),
    'due_from' => trim((string) ($_GET['due_from'] ?? '')),
    'due_to' => trim((string) ($_GET['due_to'] ?? '')),
    'report_model' => trim((string) ($_GET['report_model'] ?? 'operational')),
    'browser_timezone' => trim((string) ($_GET['browser_timezone'] ?? '')),
];

$browserTimezone = browser_timezone($filters);
$loadedFilterSignature = '';

$error = '';
$panels = [];
$agents = [];
$cards = [];
$reportedTotal = 0;

try {
    if (!empty($config['api_token'])) {
        $panels = fetch_all_panels($config);

        $agents = fetch_agents($config);
        $tagCatalog = tag_catalog_from($panels);
        $tagNameById = array_column($tagCatalog, 'name', 'id');

        if ($selectedPanelId === '' && count($panels) > 0) {
            $firstPanel = $panels[0];
            if (is_array($firstPanel)) {
                $selectedPanelId = get_field($firstPanel, ['id', 'Id']);
            }
        }

        $selectedPanel = find_panel_by_id($panels, $selectedPanelId);
        $filters['statuses'] = normalize_status_list(
            $filters['statuses'] ?? [],
            ($filters['include_archived'] ?? 'false') === 'true',
            panel_is_sales($selectedPanel)
        );
        $filters['include_archived'] = in_array('ARCHIVED', $filters['statuses'], true) ? 'true' : 'false';

        if ($shouldLoadCards && $selectedPanelId !== '' && $selectedPanelId !== '-') {
            [$cards, $reportedTotal] = fetch_all_cards($config, $selectedPanelId, $filters);
            $cards = filter_cards_by_date_range($cards, ['dueDate', 'DueDate'], $filters['due_from'], $filters['due_to'], $browserTimezone);
            $tagCatalog = array_replace($tagCatalog, tag_catalog_from($cards));
            $tagNameById = array_column($tagCatalog, 'name', 'id');
            $cards = filter_cards_by_tags($cards, $filters['tag_ids']);
            if ($filters['due_from'] !== '' || $filters['due_to'] !== '' || count($filters['tag_ids']) > 0) {
                $reportedTotal = count($cards);
            }
        }
    }
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

$tagCatalog = $tagCatalog ?? tag_catalog_from($panels);
$tagNameById = $tagNameById ?? array_column($tagCatalog, 'name', 'id');

$selectedPanel = $selectedPanel ?? find_panel_by_id($panels, $selectedPanelId);
$filters['statuses'] = normalize_status_list(
    $filters['statuses'] ?? [],
    ($filters['include_archived'] ?? 'false') === 'true',
    panel_is_sales($selectedPanel)
);
$filters['include_archived'] = in_array('ARCHIVED', $filters['statuses'], true) ? 'true' : 'false';

$steps = is_array($selectedPanel['steps'] ?? null) ? $selectedPanel['steps'] : ($selectedPanel['Steps'] ?? []);
$agentNameById = [];
foreach ($agents as $agent) {
    if (!is_array($agent)) {
        continue;
    }

    $agentName = get_field($agent, ['name', 'shortName', 'Name', 'email'], 'Sem nome');
    foreach (['id', 'Id', 'userId', 'UserId'] as $idPath) {
        $agentId = get_field($agent, [$idPath]);
        if ($agentId !== '-') {
            $agentNameById[$agentId] = $agentName;
        }
    }
}

$stepNameById = [];
if (is_array($steps)) {
    foreach ($steps as $step) {
        if (!is_array($step)) {
            continue;
        }

        $stepId = get_field($step, ['id', 'Id']);
        if ($stepId !== '-') {
            $stepNameById[$stepId] = get_field($step, ['title', 'name', 'Title', 'Name'], $stepId);
        }
    }
}

foreach ($cards as &$card) {
    if (!is_array($card)) {
        continue;
    }

    $stepId = get_field($card, ['stepId', 'StepId']);
    if ($stepId !== '-' && isset($stepNameById[$stepId])) {
        $card['resolvedStepTitle'] = $stepNameById[$stepId];
    }

    $responsibleUserId = get_field($card, ['responsibleUserId', 'ResponsibleUserId']);
    if ($responsibleUserId !== '-' && isset($agentNameById[$responsibleUserId])) {
        $card['resolvedResponsibleName'] = $agentNameById[$responsibleUserId];
    }
}
unset($card);

$filters['selected_tag_names'] = array_values(array_map(
    static fn (string $tagId): string => $tagNameById[$tagId] ?? $tagId,
    $filters['tag_ids']
));
$filters['tag_name_by_id'] = $tagNameById;
if ($shouldLoadCards) {
    $signatureParams = $_GET;
    $signatureParams['statuses'] = $filters['statuses'];
    unset($signatureParams['include_archived']);
    if (in_array('ARCHIVED', $filters['statuses'], true)) {
        $signatureParams['include_archived'] = '1';
    }
    $loadedFilterSignature = report_filter_signature($signatureParams);
}

$stepCounts = count_by($cards, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'step.title', 'step.name', 'step.Title', 'Step.Title', 'stepId', 'StepId']);
$responsibleCounts = count_by($cards, ['resolvedResponsibleName', 'responsibleUser.name', 'responsibleUser.fullName', 'ResponsibleUser.Name', 'user.name', 'responsibleUserId', 'ResponsibleUserId']);
$statusCounts = count_by_status($cards);
$tagCounts = count_by_tags($cards, $tagNameById);
$recentCards = array_slice($cards, 0, 25);

if (($error === '') && (($_GET['export'] ?? '') === 'pdf')) {
    output_pdf_report_by_model(
        $filters['report_model'],
        $cards,
        $reportedTotal,
        $filters,
        $selectedPanel,
        is_array($steps) ? $steps : [],
        $agentNameById,
        $stepCounts,
        $responsibleCounts,
        $statusCounts
    );
    exit;
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Painel Complementar CRM</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #eef3f9;
            --panel: #ffffff;
            --text: #1f2937;
            --muted: #607089;
            --line: #d4dce7;
            --accent: #5141e7;
            --accent-strong: #4338ca;
            --brand-green: #43b313;
            --good: #269b59;
            --warn: #a76112;
            --danger: #b42318;
        }

        * {
            box-sizing: border-box;
        }

        html {
            min-width: 0;
            -webkit-text-size-adjust: 100%;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: "Inter", "Segoe UI", Arial, Helvetica, sans-serif;
            line-height: 1.45;
            overflow-x: hidden;
        }

        header {
            background: #fff;
            color: var(--text);
            padding: 20px clamp(18px, 4vw, 44px) 16px;
            border-bottom: 1px solid var(--line);
            box-shadow: 0 1px 0 rgba(31, 41, 55, 0.03);
        }

        .brand {
            width: min(1180px, calc(100% - 28px));
            margin: 0 auto;
        }

        header h1 {
            margin: 0;
            font-size: clamp(22px, 2.5vw, 30px);
            font-weight: 700;
            letter-spacing: 0;
            color: var(--text);
            text-align: left;
        }

        main {
            width: min(1180px, calc(100% - 28px));
            margin: 22px auto 42px;
        }

        .notice {
            border: 1px solid #f1c77d;
            background: #fff7e8;
            color: #5f410d;
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 16px;
        }

        .notice.info {
            border-color: var(--line);
            background: #f8fbff;
            color: var(--muted);
        }

        .notice.info strong {
            color: var(--accent);
        }

        .error {
            border-color: #f2ada8;
            background: #fff1f0;
            color: var(--danger);
        }

        .toolbar, .summary, .section {
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 6px;
            box-shadow: none;
        }

        .toolbar {
            padding: 16px;
            margin-bottom: 18px;
        }

        form {
            display: grid;
            grid-template-columns: repeat(12, 1fr);
            gap: 12px;
            align-items: end;
        }

        label {
            display: grid;
            gap: 6px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        select, input[type="text"], input[type="date"] {
            width: 100%;
            border: 1px solid var(--line);
            border-radius: 6px;
            padding: 10px 11px;
            color: var(--text);
            background: #f9fbfe;
            font: inherit;
            min-width: 0;
        }

        select:focus, input[type="text"]:focus, input[type="date"]:focus {
            border-color: var(--accent);
            background: #fff;
            outline: 2px solid rgba(81, 65, 231, 0.14);
            outline-offset: 0;
        }

        button, .link-button {
            border: 0;
            border-radius: 6px;
            background: var(--accent);
            color: #fff;
            padding: 11px 14px;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            text-align: center;
            min-height: 42px;
        }

        button:hover, .link-button:hover {
            background: var(--accent-strong);
        }

        .secondary {
            background: #eef2f8;
            color: #334155;
            border: 1px solid var(--line);
        }

        .secondary:hover {
            background: #e2e8f0;
        }

        .span-2 { grid-column: span 2; }
        .span-3 { grid-column: span 3; }
        .span-4 { grid-column: span 4; }
        .span-5 { grid-column: span 5; }
        .span-6 { grid-column: span 6; }

        .tag-filter {
            display: grid;
            gap: 6px;
            align-self: stretch;
        }

        .tag-filter > span {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        .tag-picker {
            position: relative;
        }

        .tag-picker summary {
            min-height: 42px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 9px 11px;
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #f9fbfe;
            color: var(--text);
            cursor: pointer;
            list-style: none;
        }

        .tag-picker summary::-webkit-details-marker { display: none; }
        .tag-picker summary::after { content: "▾"; color: var(--muted); }
        .tag-picker[open] summary { border-color: var(--accent); background: #fff; }

        .tag-picker-menu {
            position: absolute;
            z-index: 20;
            top: calc(100% + 5px);
            left: 0;
            right: 0;
            max-height: 260px;
            overflow: auto;
            padding: 8px;
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #fff;
            box-shadow: 0 12px 28px rgba(31, 41, 55, 0.14);
        }

        .tag-picker-tools {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 8px;
            position: sticky;
            top: -8px;
            z-index: 1;
            padding: 0 0 8px;
            background: #fff;
        }

        .tag-picker-tools input { min-height: 38px; }

        .tag-clear {
            min-height: 38px;
            padding: 8px 10px;
            background: #eef2f8;
            color: #334155;
            border: 1px solid var(--line);
        }

        .tag-option {
            display: flex;
            align-items: center;
            gap: 9px;
            padding: 8px;
            color: var(--text);
            cursor: pointer;
        }

        .tag-option:hover { background: #f3f6fa; }

        .tag-swatch {
            width: 10px;
            height: 10px;
            flex: 0 0 10px;
            border-radius: 50%;
            background: var(--tag-color, #9bbcd4);
        }

        .tag-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 7px;
        }

        .tag-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 7px;
            border: 1px solid var(--line);
            border-radius: 4px;
            background: #f7f9fc;
            color: #334155;
            font-size: 12px;
        }

        .checkbox {
            display: flex;
            min-height: 42px;
            align-items: center;
            gap: 8px;
            color: var(--text);
        }

        .status-filter {
            min-width: 0;
            border: 0;
            padding: 0;
            margin: 0;
            display: grid;
            gap: 6px;
        }

        .status-filter legend {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            padding: 0;
        }

        .status-options {
            display: grid;
            grid-template-columns: repeat(4, minmax(118px, 1fr));
            gap: 10px;
        }

        .status-options .checkbox {
            min-height: 42px;
            padding: 9px 12px;
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #f9fbfe;
            font-size: 13px;
            white-space: nowrap;
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 0;
            margin-bottom: 18px;
            overflow: hidden;
        }

        .metric {
            padding: 18px;
            border-right: 1px solid var(--line);
            border-top: 3px solid transparent;
        }

        .metric:first-child {
            border-top-color: var(--brand-green);
        }

        .metric:last-child {
            border-right: 0;
        }

        .metric small {
            display: block;
            color: var(--muted);
            font-weight: 700;
            margin-bottom: 6px;
        }

        .metric strong {
            display: block;
            font-size: 30px;
            line-height: 1.1;
            color: #253047;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 18px;
        }

        .section {
            padding: 18px;
            overflow-x: auto;
        }

        .section h2 {
            margin: 0 0 14px;
            font-size: 16px;
            color: #253047;
        }

        .bar-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 52px;
            gap: 12px;
            align-items: center;
            margin: 12px 0;
        }

        .bar-label {
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .bar-track {
            grid-column: 1 / -1;
            height: 8px;
            background: #edf2f7;
            border-radius: 999px;
            overflow: hidden;
        }

        .bar-fill {
            height: 100%;
            width: var(--width);
            background: #9bbcd4;
        }

        table {
            width: 100%;
            min-width: 820px;
            border-collapse: collapse;
            font-size: 14px;
        }

        th, td {
            padding: 10px 8px;
            border-bottom: 1px solid var(--line);
            text-align: left;
            vertical-align: top;
        }

        th {
            color: #4f5f77;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0;
            background: #f7f9fc;
        }

        .empty {
            color: var(--muted);
            padding: 12px 0;
        }

        .loading-overlay {
            position: fixed;
            inset: 0;
            z-index: 1000;
            display: none;
            align-items: center;
            justify-content: center;
            background: rgba(238, 243, 249, 0.84);
            padding: 20px;
        }

        .loading-overlay.is-visible {
            display: flex;
        }

        .loading-box {
            width: min(360px, 100%);
            border: 1px solid var(--line);
            border-radius: 6px;
            background: #fff;
            padding: 22px;
            text-align: center;
            box-shadow: 0 12px 32px rgba(31, 41, 55, 0.14);
        }

        .loading-spinner {
            width: 34px;
            height: 34px;
            margin: 0 auto 14px;
            border: 3px solid #dbe4ef;
            border-top-color: var(--accent);
            border-radius: 999px;
            animation: spin 0.8s linear infinite;
        }

        .loading-title {
            margin: 0 0 6px;
            color: var(--text);
            font-size: 17px;
            font-weight: 700;
        }

        .loading-text {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
        }

        .loading-action {
            display: none;
            margin: 16px auto 0;
            min-width: 120px;
        }

        .loading-overlay.has-action .loading-action {
            display: inline-block;
        }

        .loading-overlay.has-action .loading-spinner {
            display: none;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        @media (max-width: 900px) {
            header {
                padding: 16px 14px 12px;
            }

            .brand {
                width: 100%;
            }

            main {
                width: calc(100% - 20px);
                margin: 12px auto 28px;
            }

            form, .grid {
                grid-template-columns: 1fr;
            }

            .span-2, .span-3, .span-4, .span-5, .span-6 {
                grid-column: auto;
            }

            .summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .metric {
                border-right: 0;
                border-bottom: 1px solid var(--line);
                padding: 14px;
            }

            .metric:last-child {
                border-bottom: 0;
            }

            .metric strong {
                font-size: 26px;
            }
        }

        @media (max-width: 560px) {
            header h1 {
                font-size: 22px;
                line-height: 1.18;
            }

            .toolbar {
                padding: 12px;
            }

            label {
                font-size: 12px;
            }

            select, input[type="text"], input[type="date"], button, .link-button {
                min-height: 44px;
                font-size: 15px;
            }

            button {
                width: 100%;
            }

            .summary {
                grid-template-columns: 1fr;
            }

            .metric {
                border-top-width: 0;
            }

            .metric:first-child {
                border-top-width: 3px;
            }

            .section {
                padding: 12px;
            }

            .tag-picker-menu {
                position: static;
                margin-top: 5px;
                box-shadow: none;
            }

            .status-options {
                grid-template-columns: 1fr 1fr;
            }

            .bar-row {
                grid-template-columns: minmax(0, 1fr) 44px;
                gap: 8px;
            }

            table {
                min-width: 760px;
                font-size: 13px;
            white-space: nowrap;
            }

            th, td {
                padding: 8px 7px;
            }
        }
    </style>
</head>
<body>
<div class="loading-overlay" id="loadingOverlay" role="status" aria-live="polite" aria-hidden="true">
    <div class="loading-box">
        <div class="loading-spinner" aria-hidden="true"></div>
        <p class="loading-title" id="loadingTitle">Carregando informações...</p>
        <p class="loading-text" id="loadingText">Isso pode levar algum tempo conforme o volume de cards.</p>
        <button type="button" class="loading-action" id="loadingClose">Entendi</button>
    </div>
</div>
<header>
    <div class="brand">
        <h1>Painel Complementar CRM</h1>
    </div>
</header>

<main>
    <?php if (empty($config['api_token'])): ?>
        <div class="notice">
            Configure o token permanente em <strong>config.php</strong> ou na variável de ambiente <strong>FLWCHAT_API_TOKEN</strong>.
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (!$shouldLoadCards && $error === ''): ?>
        <div class="notice info">
            Selecione os filtros e clique em <strong>Atualizar</strong> para carregar as informações.
        </div>
    <?php endif; ?>

    <section class="toolbar">
        <form method="get">
            <?php if (request_user_id() !== ''): ?>
                <input type="hidden" name="user_id" value="<?= h(request_user_id()) ?>">
            <?php endif; ?>
            <?php if (request_company_id() !== ''): ?>
                <input type="hidden" name="company_id" value="<?= h(request_company_id()) ?>">
            <?php endif; ?>
            <input type="hidden" name="load" value="1">
            <input type="hidden" name="loaded_filter_signature" id="loaded_filter_signature" value="<?= h($loadedFilterSignature) ?>">
            <input type="hidden" name="browser_timezone" id="browser_timezone" value="<?= h($filters['browser_timezone']) ?>">
            <label class="span-4">
                Painel
                <select name="panel_id">
                    <?php if (count($panels) === 0): ?>
                        <option value="">Nenhum painel carregado</option>
                    <?php endif; ?>
                    <?php foreach ($panels as $panel): ?>
                        <?php if (!is_array($panel)) { continue; } ?>
                        <?php $panelId = get_field($panel, ['id', 'Id']); ?>
                        <option value="<?= h($panelId) ?>" data-panel-type="<?= h(strtoupper(get_field($panel, ['type', 'Type'], ''))) ?>" <?= $panelId === $selectedPanelId ? 'selected' : '' ?>>
                            <?= h(panel_display_name($panel, $panelId)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="span-3">
                Etapa
                <select name="step_id">
                    <option value="">Todas</option>
                    <?php if (is_array($steps)): ?>
                        <?php foreach ($steps as $step): ?>
                            <?php if (!is_array($step)) { continue; } ?>
                            <?php $stepId = get_field($step, ['id', 'Id']); ?>
                            <option value="<?= h($stepId) ?>" <?= $stepId === $filters['step_id'] ? 'selected' : '' ?>>
                                <?= h(get_field($step, ['title', 'name', 'Title', 'Name'], $stepId)) ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </label>

            <label class="span-3">
                Busca
                <input type="text" name="text" value="<?= h($filters['text']) ?>" placeholder="Nome, telefone, card...">
            </label>

            <label class="span-2">
                Responsável
                <select name="responsible_user_id">
                    <option value="">Todos</option>
                    <?php foreach ($agents as $agent): ?>
                        <?php if (!is_array($agent)) { continue; } ?>
                        <?php $agentUserId = get_field($agent, ['userId', 'UserId', 'id', 'Id']); ?>
                        <option value="<?= h($agentUserId) ?>" <?= $agentUserId === $filters['responsible_user_id'] ? 'selected' : '' ?>>
                            <?= h(get_field($agent, ['name', 'shortName', 'Name', 'email'], $agentUserId)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div class="tag-filter span-6">
                <span>Etiquetas</span>
                <details class="tag-picker" id="tagPicker">
                    <summary id="tagPickerSummary">
                        <?= count($filters['tag_ids']) > 0 ? h(count($filters['tag_ids']) . ' selecionada(s)') : 'Todas as etiquetas' ?>
                    </summary>
                    <div class="tag-picker-menu">
                        <div class="tag-picker-tools">
                            <input type="text" id="tagSearch" placeholder="Pesquisar etiqueta..." autocomplete="off">
                            <button type="button" class="tag-clear" id="tagClear">Limpar</button>
                        </div>
                        <?php if (count($tagCatalog) === 0): ?>
                            <div class="empty">Nenhuma etiqueta disponível.</div>
                        <?php else: ?>
                            <?php foreach ($tagCatalog as $tag): ?>
                                <label class="tag-option">
                                    <input type="checkbox" name="tag_ids[]" value="<?= h($tag['id']) ?>" <?= in_array($tag['id'], $filters['tag_ids'], true) ? 'checked' : '' ?>>
                                    <span class="tag-swatch" style="--tag-color: <?= h($tag['color']) ?>"></span>
                                    <span><?= h($tag['name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </details>
                <?php if (count($filters['selected_tag_names']) > 0): ?>
                    <div class="tag-chips">
                        <?php foreach ($filters['selected_tag_names'] as $tagName): ?>
                            <span class="tag-chip"><?= h($tagName) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <fieldset class="status-filter span-6">
                <legend>Situação</legend>
                <div class="status-options">
                    <?php foreach (status_filter_options(true) as $statusId => $statusLabel): ?>
                        <?php $salesOnlyStatus = in_array($statusId, ['WON', 'LOST'], true); ?>
                        <?php $hideStatus = $salesOnlyStatus && !panel_is_sales($selectedPanel); ?>
                        <label class="checkbox" data-sales-status="<?= $salesOnlyStatus ? '1' : '0' ?>" <?= $hideStatus ? 'hidden' : '' ?>>
                            <input type="checkbox" name="statuses[]" value="<?= h($statusId) ?>" <?= in_array($statusId, $filters['statuses'], true) ? 'checked' : '' ?> <?= $hideStatus ? 'disabled' : '' ?>>
                            <?= h($statusLabel) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <label class="span-2">
                Criação de
                <input type="date" name="created_from" value="<?= h($filters['created_from']) ?>">
            </label>

            <label class="span-2">
                Criação até
                <input type="date" name="created_to" value="<?= h($filters['created_to']) ?>">
            </label>

            <label class="span-2">
                Atualização de
                <input type="date" name="updated_from" value="<?= h($filters['updated_from']) ?>">
            </label>

            <label class="span-2">
                Atualização até
                <input type="date" name="updated_to" value="<?= h($filters['updated_to']) ?>">
            </label>

            <label class="span-2">
                Vencimento de
                <input type="date" name="due_from" value="<?= h($filters['due_from']) ?>">
            </label>

            <label class="span-2">
                Vencimento até
                <input type="date" name="due_to" value="<?= h($filters['due_to']) ?>">
            </label>

            <label class="span-3">
                Modelo do relatório
                <select name="report_model">
                    <?php
                    $reportModels = [
                        'operational' => 'Operacional',
                        'executive' => 'Resumo executivo',
                        'productivity' => 'Produtividade por atendente',
                        'due' => 'Vencimentos e pendências',
                    ];
                    ?>
                    <?php foreach ($reportModels as $modelId => $modelLabel): ?>
                        <option value="<?= h($modelId) ?>" <?= $modelId === $filters['report_model'] ? 'selected' : '' ?>>
                            <?= h($modelLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <button class="span-2" type="submit">Atualizar</button>
            <button class="span-2 secondary" type="submit" name="export" value="pdf">Exportar PDF</button>
        </form>
    </section>

    <section class="summary" aria-label="Resumo">
        <div class="metric">
            <small>Cards carregados</small>
            <strong><?= h(count($cards)) ?></strong>
        </div>
        <div class="metric">
            <small>Total apos filtros</small>
            <strong><?= h($reportedTotal) ?></strong>
        </div>
        <div class="metric">
            <small>Etapas com cards</small>
            <strong><?= h(count($stepCounts)) ?></strong>
        </div>
        <div class="metric">
            <small>Responsaveis</small>
            <strong><?= h(count($responsibleCounts)) ?></strong>
        </div>
    </section>

    <div class="grid">
        <?php
        $groups = [
            'Cards por etapa' => $stepCounts,
            'Cards por responsável' => $responsibleCounts,
            'Cards por status' => $statusCounts,
            'Cards por etiqueta' => $tagCounts,
        ];
        ?>
        <?php foreach ($groups as $title => $counts): ?>
            <section class="section">
                <h2><?= h($title) ?></h2>
                <?php if (count($counts) === 0): ?>
                    <div class="empty">Sem dados para exibir.</div>
                <?php else: ?>
                    <?php $max = max($counts); ?>
                    <?php foreach ($counts as $label => $count): ?>
                        <div class="bar-row" title="<?= h($label) ?>">
                            <div class="bar-label"><?= h($label) ?></div>
                            <strong><?= h($count) ?></strong>
                            <div class="bar-track">
                                <div class="bar-fill" style="--width: <?= h((int) round(($count / $max) * 100)) ?>%;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>

    <section class="section">
        <h2>Cards recentes</h2>
        <?php if (count($recentCards) === 0): ?>
            <div class="empty">Nenhum card encontrado.</div>
        <?php else: ?>
            <table>
                <thead>
                <tr>
                    <th>Card</th>
                    <th>Contato</th>
                    <th>Etapa</th>
                    <th>Responsável</th>
                    <th>Etiquetas</th>
                    <th>Criado em</th>
                    <th>Atualizado em</th>
                    <th>Vencimento</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentCards as $card): ?>
                    <?php if (!is_array($card)) { continue; } ?>
                    <tr>
                        <td><?= h(get_field($card, ['title', 'name', 'Title', 'Name', 'id', 'Id'])) ?></td>
                        <td><?= h(get_field($card, ['contact.name', 'contact.fullName', 'Contact.Name', 'phone', 'Phone'])) ?></td>
                        <td><?= h(get_field($card, ['stepTitle', 'StepTitle', 'resolvedStepTitle', 'step.title', 'step.name', 'Step.Title', 'Step.Name', 'stepId', 'StepId'])) ?></td>
                        <td><?= h(get_field($card, ['resolvedResponsibleName', 'responsibleUser.name', 'responsibleUser.fullName', 'ResponsibleUser.Name', 'responsibleUserId', 'ResponsibleUserId'])) ?></td>
                        <td><?= h(card_tag_label($card, $tagNameById)) ?></td>
                        <td><?= h(display_datetime(get_field($card, ['createdAt', 'CreatedAt']), $browserTimezone)) ?></td>
                        <td><?= h(display_datetime(get_field($card, ['updatedAt', 'UpdatedAt']), $browserTimezone)) ?></td>
                        <td><?= h(display_datetime(get_field($card, ['dueDate', 'DueDate']), $browserTimezone)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
<script>
    (function () {
        var timezone = '';
        try {
            timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        } catch (error) {
            timezone = '';
        }

        var input = document.getElementById('browser_timezone');
        if (input && timezone) {
            input.value = timezone;
        }

        var forms = document.querySelectorAll('form');
        var overlay = document.getElementById('loadingOverlay');
        var loadingTitle = document.getElementById('loadingTitle');
        var loadingText = document.getElementById('loadingText');
        var loadingClose = document.getElementById('loadingClose');
        var submitAction = '';

        function hideOverlay() {
            if (overlay) {
                overlay.classList.remove('is-visible');
                overlay.classList.remove('has-action');
                overlay.setAttribute('aria-hidden', 'true');
            }
        }

        function showOverlay(title, text) {
            if (loadingTitle && loadingText) {
                loadingTitle.textContent = title;
                loadingText.textContent = text;
            }

            if (overlay) {
                overlay.classList.add('is-visible');
                overlay.classList.remove('has-action');
                overlay.setAttribute('aria-hidden', 'false');
            }
        }

        function showOverlayMessage(title, text) {
            showOverlay(title, text);
            if (overlay) {
                overlay.classList.add('has-action');
            }
        }

        if (loadingClose) {
            loadingClose.addEventListener('click', hideOverlay);
        }

        function appendAccessParams(url) {
            var current = new URL(window.location.href);
            ['company_id', 'companyId', 'company', 'user_id', 'userId', 'uid', 'browser_timezone'].forEach(function (key) {
                var value = current.searchParams.get(key);
                if (value && !url.searchParams.get(key)) {
                    url.searchParams.set(key, value);
                }
            });
            return url;
        }

        function pollReportJob(jobId) {
            var statusUrl = appendAccessParams(new URL(window.location.pathname, window.location.origin));
            statusUrl.searchParams.set('export', 'status');
            statusUrl.searchParams.set('job_id', jobId);

            return fetch(statusUrl.toString(), { headers: { 'Accept': 'application/json' } })
                .then(function (response) {
                    return response.json().then(function (payload) {
                        if (!response.ok) {
                            throw new Error(payload.message || 'Falha ao gerar relatório.');
                        }
                        return payload;
                    });
                })
                .then(function (payload) {
                    if (payload.status === 'ready') {
                        return payload;
                    }

                    if (payload.status === 'error') {
                        throw new Error(payload.message || 'Falha ao gerar relatório.');
                    }

                    return new Promise(function (resolve) {
                        window.setTimeout(resolve, 1200);
                    }).then(function () {
                        return pollReportJob(jobId);
                    });
                });
        }

        function startReportJob(form) {
            var current = new URL(window.location.href);
            if (!current.searchParams.get('load')) {
                showOverlayMessage('Carregue as informações antes de gerar o relatório.', 'Clique em Atualizar para carregar os dados com os filtros selecionados.');
                return Promise.resolve();
            }

            var startUrl = new URL(window.location.pathname, window.location.origin);
            var params = new URLSearchParams(new FormData(form));
            params.set('export', 'start');

            return fetch(startUrl.toString() + '?' + params.toString(), { headers: { 'Accept': 'application/json' } })
                .then(function (response) {
                    return response.json().then(function (payload) {
                        if (!response.ok) {
                            throw new Error(payload.message || 'Falha ao iniciar relatório.');
                        }
                        return payload;
                    });
                })
                .then(function (payload) {
                    if (!payload.job_id) {
                        throw new Error('Relatório inválido.');
                    }
                    return pollReportJob(payload.job_id);
                })
                .then(function (payload) {
                    var downloadUrl = appendAccessParams(new URL(payload.download_url, window.location.href));
                    var iframe = document.createElement('iframe');
                    iframe.style.display = 'none';
                    iframe.src = downloadUrl.toString();
                    document.body.appendChild(iframe);
                    hideOverlay();
                    window.setTimeout(function () {
                        iframe.remove();
                    }, 30000);
                })
                .catch(function (error) {
                    showOverlayMessage('Não foi possível gerar o relatório.', error.message || 'Tente novamente em instantes.');
                });
        }

        document.querySelectorAll('button[type="submit"]').forEach(function (button) {
            button.addEventListener('click', function () {
                submitAction = button.name === 'export' ? 'export' : 'update';
            });
        });

        forms.forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (submitAction === 'export') {
                    event.preventDefault();
                    showOverlay('Gerando relatório...', 'Isso pode levar algum tempo conforme o volume de cards.');
                    startReportJob(form);
                    return;
                }

                showOverlay('Carregando informações...', 'Isso pode levar algum tempo conforme o volume de cards.');
            });
        });

        var tagPickerSummary = document.getElementById('tagPickerSummary');
        var tagCheckboxes = document.querySelectorAll('input[name="tag_ids[]"]');
        var tagSearch = document.getElementById('tagSearch');
        var tagClear = document.getElementById('tagClear');
        function updateTagSummary() {
            if (!tagPickerSummary) {
                return;
            }
            var selected = Array.prototype.filter.call(tagCheckboxes, function (checkbox) {
                return checkbox.checked;
            }).length;
            tagPickerSummary.textContent = selected > 0 ? selected + ' selecionada(s)' : 'Todas as etiquetas';
        }
        tagCheckboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', updateTagSummary);
        });
        if (tagSearch) {
            tagSearch.addEventListener('input', function () {
                var query = tagSearch.value.toLocaleLowerCase('pt-BR').trim();
                document.querySelectorAll('.tag-option').forEach(function (option) {
                    option.hidden = query !== '' && option.textContent.toLocaleLowerCase('pt-BR').indexOf(query) === -1;
                });
            });
        }
        if (tagClear) {
            tagClear.addEventListener('click', function () {
                tagCheckboxes.forEach(function (checkbox) {
                    checkbox.checked = false;
                });
                updateTagSummary();
            });
        }

        var panelSelect = document.querySelector('select[name="panel_id"]');
        function updateStatusVisibility() {
            if (!panelSelect) {
                return;
            }

            var selectedOption = panelSelect.options[panelSelect.selectedIndex];
            var isSales = selectedOption && selectedOption.dataset.panelType === 'SALES';
            document.querySelectorAll('[data-sales-status="1"]').forEach(function (option) {
                var checkbox = option.querySelector('input[type="checkbox"]');
                option.hidden = !isSales;
                if (checkbox) {
                    checkbox.disabled = !isSales;
                    if (!isSales) {
                        checkbox.checked = false;
                    }
                }
            });
        }

        if (panelSelect) {
            panelSelect.addEventListener('change', updateStatusVisibility);
            updateStatusVisibility();
        }

        if (!timezone) {
            return;
        }

        var url = new URL(window.location.href);
        if (!url.searchParams.get('browser_timezone')) {
            url.searchParams.set('browser_timezone', timezone);
            window.location.replace(url.toString());
        }
    }());
</script>
</body>
</html>
