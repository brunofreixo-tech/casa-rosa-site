<?php
/**
 * Casa Rosa — sincronização da agenda do EVO para o site.
 *
 * Lê a agenda de atividades (GET /api/v1/activities/schedule) da semana atual e da seguinte,
 * guarda só os campos públicos e grava public_html/data/grade.json, que o site lê.
 *
 * Roda só pela linha de comando (cron da Hostinger). A pasta _sync é bloqueada para a web.
 *
 *   php evo-sync.php                  execução normal (respeita a janela de horário)
 *   php evo-sync.php --force          ignora a janela de horário e aceita semana vazia
 *   php evo-sync.php --dry-run        mostra o resultado e não grava nada
 *   php evo-sync.php --fixture=DIR    lê DIR/AAAA-MM-DD.json (domingo da semana) em vez de chamar a API
 *   php evo-sync.php --now="2026-12-07 10:00"   simula outro momento (testes)
 *
 * Configuração: arquivo evo-config.php FORA do public_html (um nível acima), que retorna um array:
 *   return [
 *     'dns'   => 'casarosa',            // DNS da academia no EVO
 *     'token' => '...',                 // token da filial (só leitura de Activities)
 *     'idBranch' => null,               // número da filial, se houver mais de uma
 *     'gruposEncontros' => [],          // idGroupActivity dos encontros especiais (cursos, workshops, talks)
 *     'horaInicio' => 8, 'horaFim' => 20,  // janela de horário em que o robô busca dados
 *     'horasSemanaSeguinte' => [8, 14],    // horas em que a semana seguinte também é buscada
 *     'limiteDiario' => 40,             // trava de segurança de chamadas por dia
 *   ];
 * O caminho pode ser trocado pela variável de ambiente EVO_CONFIG.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

const API_BASE = 'https://evo-integracao-api.w12app.com.br';
const TZ = 'America/Sao_Paulo';
const DIAS_EXIBIDOS = 14;

// Situações do EVO (EStatusAtividade)
const ST_ENCERRADAS = [3, 6, 10, 11];   // reserva encerrada, finalizada, livre encerrada, restrita encerrada
const ST_LOTADAS = [2, 15];             // lotada (com e sem fila de espera)
const ST_CANCELADA = 7;

$dirSync = __DIR__;
$dirPublico = dirname(__DIR__);
$arqSaida = $dirPublico . '/data/grade.json';
$arqEstado = $dirSync . '/estado.json';
$dirLog = $dirSync . '/log';

$opts = getopt('', ['force', 'dry-run', 'fixture:', 'now:', 'config:']);
$force = isset($opts['force']);
$dry = isset($opts['dry-run']);
$fixture = $opts['fixture'] ?? null;

$tz = new DateTimeZone(TZ);
$agora = isset($opts['now']) ? new DateTimeImmutable($opts['now'], $tz) : new DateTimeImmutable('now', $tz);

function logar(string $msg): void
{
    global $dirLog, $agora, $dry;
    $linha = $agora->format('Y-m-d H:i') . ' ' . $msg;
    fwrite(STDERR, $linha . PHP_EOL);
    if ($dry) {
        return;
    }
    if (!is_dir($dirLog)) {
        @mkdir($dirLog, 0750, true);
    }
    @file_put_contents($dirLog . '/sync-' . $agora->format('Y-m') . '.log', $linha . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function gravarAtomico(string $arq, string $conteudo): void
{
    $dir = dirname($arq);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $tmp = $arq . '.tmp-' . getmypid();
    if (file_put_contents($tmp, $conteudo, LOCK_EX) === false || !rename($tmp, $arq)) {
        @unlink($tmp);
        throw new RuntimeException("não consegui gravar $arq");
    }
}

// ---------- configuração ----------
$arqConfig = $opts['config'] ?? (getenv('EVO_CONFIG') ?: dirname($dirPublico) . '/evo-config.php');
$cfg = [
    'dns' => '', 'token' => '', 'idBranch' => null, 'gruposEncontros' => [],
    'horaInicio' => 8, 'horaFim' => 20, 'horasSemanaSeguinte' => [8, 14], 'limiteDiario' => 40,
    'apiBase' => API_BASE,
];
if (is_file($arqConfig)) {
    $lido = require $arqConfig;
    if (is_array($lido)) {
        $cfg = array_merge($cfg, $lido);
    }
} elseif ($fixture === null) {
    logar("ERRO configuração não encontrada em $arqConfig");
    exit(2);
}

// ---------- janela de horário ----------
$hora = (int) $agora->format('G');
if (!$force && ($hora < (int) $cfg['horaInicio'] || $hora > (int) $cfg['horaFim'])) {
    exit(0); // fora da janela: não gasta chamada
}

// ---------- estado (contador diário e semanas em cache) ----------
$estado = ['dia' => '', 'chamadas' => 0, 'semanas' => []];
if (is_file($arqEstado)) {
    $e = json_decode((string) file_get_contents($arqEstado), true);
    if (is_array($e)) {
        $estado = array_merge($estado, $e);
    }
}
$hoje = $agora->format('Y-m-d');
if ($estado['dia'] !== $hoje) {
    $estado['dia'] = $hoje;
    $estado['chamadas'] = 0;
}

// ---------- busca ----------
function domingoDe(DateTimeImmutable $d): DateTimeImmutable
{
    return $d->setTime(0, 0)->modify('-' . (int) $d->format('w') . ' days');
}

/** @return array|null lista de aulas cruas, ou null em caso de falha */
function buscarSemana(DateTimeImmutable $domingo): ?array
{
    global $cfg, $fixture, $estado;
    $data = $domingo->format('Y-m-d');
    if ($fixture !== null) {
        $arq = rtrim($fixture, '/') . "/$data.json";
        if (!is_file($arq)) {
            logar("AVISO fixture sem a semana $data");
            return [];
        }
        $j = json_decode((string) file_get_contents($arq), true);
        return is_array($j) ? $j : null;
    }
    if ($estado['chamadas'] >= (int) $cfg['limiteDiario']) {
        logar("AVISO limite diário de {$cfg['limiteDiario']} chamadas atingido, semana $data não buscada");
        return null;
    }
    $q = ['date' => $data, 'showFullWeek' => 'true', 'take' => 500];
    if (!empty($cfg['idBranch'])) {
        $q['idBranch'] = (int) $cfg['idBranch'];
    }
    $url = rtrim((string) $cfg['apiBase'], '/') . '/api/v1/activities/schedule?' . http_build_query($q);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => $cfg['dns'] . ':' . $cfg['token'],
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);
    $corpo = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $erro = curl_error($ch);
    curl_close($ch);
    $estado['chamadas']++;
    if ($corpo === false || $codigo !== 200) {
        logar("ERRO semana $data: HTTP $codigo " . ($erro ?: substr((string) $corpo, 0, 200)));
        return null;
    }
    $j = json_decode((string) $corpo, true);
    if (!is_array($j)) {
        logar("ERRO semana $data: resposta não é uma lista JSON");
        return null;
    }
    return $j;
}

$sem0 = domingoDe($agora);
$sem1 = $sem0->modify('+7 days');
$alvos = [$sem0];
$k1 = $sem1->format('Y-m-d');
$cache1 = $estado['semanas'][$k1] ?? null;
$velho1 = !$cache1 || (strtotime($cache1['buscadoEm'] ?? '1970-01-01') < $agora->getTimestamp() - 12 * 3600);
if ($force || $fixture !== null || in_array($hora, array_map('intval', (array) $cfg['horasSemanaSeguinte']), true) || $velho1) {
    $alvos[] = $sem1;
}

$falhas = 0;
foreach ($alvos as $dom) {
    $k = $dom->format('Y-m-d');
    $cru = buscarSemana($dom);
    if ($cru === null) {
        $falhas++;
        continue;
    }
    $anterior = $estado['semanas'][$k]['aulas'] ?? [];
    if (count($cru) === 0 && count($anterior) > 0 && !$force) {
        logar("AVISO semana $k veio vazia; mantida a versão anterior (" . count($anterior) . " aulas). Use --force se a casa estiver fechada.");
        continue;
    }
    $estado['semanas'][$k] = ['buscadoEm' => $agora->format(DATE_ATOM), 'aulas' => $cru];
}
// descarta semanas que já passaram
foreach (array_keys($estado['semanas']) as $k) {
    if ($k < $sem0->format('Y-m-d')) {
        unset($estado['semanas'][$k]);
    }
}

// ---------- montagem do grade.json (só campos públicos) ----------
function primeiroNome(?string $nome): string
{
    $nome = trim((string) $nome);
    if ($nome === '') {
        return '';
    }
    $p = preg_split('/\s+/u', $nome);
    return mb_convert_case($p[0], MB_CASE_TITLE, 'UTF-8');
}

function hhmm(?string $t): string
{
    return preg_match('/^(\d{1,2}):(\d{2})/', (string) $t, $m) ? sprintf('%02d:%s', (int) $m[1], $m[2]) : '';
}

$grupos = array_map('intval', (array) $cfg['gruposEncontros']);
$limite = $agora->setTime(0, 0)->modify('+' . DIAS_EXIBIDOS . ' days')->format('Y-m-d');
$aulas = [];
$descricoes = [];
$vistos = [];
foreach ($estado['semanas'] as $sem) {
    foreach ($sem['aulas'] as $a) {
        if (!is_array($a)) {
            continue;
        }
        $status = (int) ($a['status'] ?? 1);
        if (in_array($status, ST_ENCERRADAS, true)) {
            continue;
        }
        $data = substr((string) ($a['activityDate'] ?? ''), 0, 10);
        $ini = hhmm($a['startTime'] ?? null);
        $fim = hhmm($a['endTime'] ?? null);
        $nome = trim((string) ($a['name'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || $nome === '' || $ini === '') {
            continue;
        }
        if ($data < $hoje || $data >= $limite) {
            continue;
        }
        if ($data === $hoje && $fim !== '' && $fim <= $agora->format('H:i')) {
            continue; // já terminou hoje
        }
        $id = (int) ($a['idAtividadeSessao'] ?? 0);
        $chave = $id ?: "$data|$ini|$nome|" . ($a['instructor'] ?? '');
        if (isset($vistos[$chave])) {
            continue;
        }
        $vistos[$chave] = true;

        $cap = isset($a['capacity']) ? (int) $a['capacity'] : null;
        $ocup = (int) ($a['ocupation'] ?? 0);
        $vagas = $cap !== null && $cap > 0 ? max(0, $cap - $ocup) : null;
        if ($status === ST_CANCELADA) {
            $situacao = 'cancelada';
        } elseif (in_array($status, ST_LOTADAS, true) || $vagas === 0) {
            $situacao = 'lotada';
            $vagas = 0;
        } else {
            $situacao = 'aberta';
        }
        $tipo = in_array((int) ($a['idGroupActivity'] ?? 0), $grupos, true) ? 'encontro' : 'oficina';

        $aulas[] = [
            'id' => $id,
            'tipo' => $tipo,
            'data' => $data,
            'inicio' => $ini,
            'fim' => $fim,
            'tecnica' => $nome,
            'professora' => primeiroNome($a['instructor'] ?? null),
            'vagas' => $vagas,
            'situacao' => $situacao,
        ];
        $desc = trim(strip_tags((string) ($a['description'] ?? '')));
        if ($desc !== '' && !isset($descricoes[$nome])) {
            $descricoes[$nome] = mb_substr($desc, 0, 600);
        }
    }
}
usort($aulas, fn($x, $y) => [$x['data'], $x['inicio'], $x['tecnica'], $x['professora']] <=> [$y['data'], $y['inicio'], $y['tecnica'], $y['professora']]);

$saida = [
    'versao' => 1,
    'atualizadoEm' => $agora->format(DATE_ATOM),
    'aulas' => $aulas,
    'descricoes' => (object) $descricoes,
];
$json = json_encode($saida, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

if ($dry) {
    echo $json, PHP_EOL;
    fwrite(STDERR, "chamadas hoje: {$estado['chamadas']} · aulas: " . count($aulas) . " · falhas: $falhas" . PHP_EOL);
    exit($falhas ? 1 : 0);
}

if ($falhas === count($alvos) && is_file($arqSaida)) {
    gravarAtomico($arqEstado, json_encode($estado));
    logar("ERRO nenhuma semana atualizada; grade.json anterior mantido");
    exit(1);
}
gravarAtomico($arqSaida, $json);
gravarAtomico($arqEstado, json_encode($estado));
logar('OK ' . count($aulas) . " aulas · chamadas hoje {$estado['chamadas']}" . ($falhas ? " · $falhas falha(s)" : ''));
exit($falhas ? 1 : 0);
