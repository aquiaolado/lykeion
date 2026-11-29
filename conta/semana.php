<?php
// Lykeion (29/11/2026, Paulo: pôr a newsletter semanal a sair): «A semana na ciência», a newsletter de segunda de manhã para
// quem se inscreve só com o email, sem conta. É igual para todos: os destaques da semana (imprensa/semana.csv, a mesma escolha
// da página para jornalistas), as provas públicas dos próximos 7 dias e os prazos de bolsas e prémios a fechar.
// Quem tem conta e segue instituições ou áreas recebe a versão à medida (conta/lykeion.php) e não recebe esta.
// Inscrição com confirmação por email (dupla). Guarda só o email, a data e de que página veio; nada vai para o GitHub.
//   POST email=…            → inscreve e manda o email de confirmação (formulários do site; com Accept: application/json responde JSON)
//   GET/POST ?confirmar=TOK → confirma (o GET pede um clique: os leitores de email abrem as ligações sozinhos)
//   GET/POST ?sair=TOK      → deixa de receber (também o «cancelar» de um clique do Gmail, List-Unsubscribe-Post)
//   GET  ?ver               → a edição desta semana no navegador (é pública: é a mesma para todos)
//   GET  ?estado            → só números: inscritos, por confirmar, enviados esta semana
//   GET  ?teste             → manda já a edição desta semana só para o email dos avisos do Lykeion (no máximo 3 por dia)
//   GET  ?correr            → um lote do envio de segunda; quem o chama é o inscrever.php?tarefas (o vigia do servidor, de
//                              15 em 15 min), por isso não depende do horário do GitHub, que chega 10 horas atrasado
foreach ([__DIR__ . '/../privado', __DIR__ . '/../../privado'] as $d) if (is_file("$d/db.php") && (is_file("$d/config.php") || is_file(dirname((string) realpath($d), 2) . '/privado/config.php') || (is_file("$d/config_caminho.php") && (include "$d/config_caminho.php")))) { require_once "$d/db.php"; break; }
if (!defined('SEMANA_LIB') && !function_exists('bd')) { http_response_code(503); exit('As contas ainda não estão ligadas neste servidor.'); }
$URL = 'https://lykeion.pt/';  // o gerar_lagenda.py troca para https://lykeion.pt/ na cópia do Lykeion
date_default_timezone_set('Europe/Lisbon');
const SEM_LOTE = 30;           // emails por chamada (o vigia chama de 15 em 15 min; a Hostinger aguenta bem ~120/hora)
const SEM_MAX_IP = 5;          // inscrições por dia e por endereço (contra o lixo)
const SEM_HORA = 8;            // segunda, a partir das 8h (as 11h se a lista da semana ainda não tiver sido refeita nesse dia)

function sm_bd(): PDO {
  static $ok = false; $pdo = bd();
  if (!$ok) {
    $cs = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS ly_semana (id INTEGER PRIMARY KEY " . ($cs ? 'AUTO_INCREMENT' : 'AUTOINCREMENT') . ", email VARCHAR(190) UNIQUE, tok VARCHAR(32), estado VARCHAR(10), criado_em VARCHAR(19), confirmado_em VARCHAR(19), origem VARCHAR(60), ip VARCHAR(64))$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ly_semana_envios (inscrito_id INT, semana VARCHAR(8), enviado_em VARCHAR(19), PRIMARY KEY (inscrito_id, semana))$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ly_semana_meta (chave VARCHAR(64) PRIMARY KEY, valor TEXT)$cs");
    $ok = true;
  }
  return $pdo;
}
function sm_meta(string $k, ?string $v = null): string {
  if ($v === null) { $q = sm_bd()->prepare('SELECT valor FROM ly_semana_meta WHERE chave = ?'); $q->execute([$k]); return (string)$q->fetchColumn(); }
  sm_bd()->prepare('DELETE FROM ly_semana_meta WHERE chave = ?')->execute([$k]);
  sm_bd()->prepare('INSERT INTO ly_semana_meta (chave, valor) VALUES (?,?)')->execute([$k, $v]); return $v;
}
function sm_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function sm_acad(): array { static $d = null; return $d ?? ($d = json_decode((string)@file_get_contents(__DIR__ . '/../academia.json'), true) ?: ['ev' => [], 'inst' => [], 'pzs' => []]); }
function sm_inst(string $i): string { $r = sm_acad()['inst'][$i] ?? null; return $r ? (string)($r[1] ?: $r[0]) : ''; }
const SM_MES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const SM_SEM = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
function sm_dia(string $d): string { $t = strtotime($d); return SM_SEM[(int)date('w', $t)] . ' ' . (int)date('j', $t) . ' ' . SM_MES[(int)date('n', $t) - 1]; }
function sm_hora(string $h): string { return preg_match('/(\d{1,2})[h:](\d{2})?/', $h, $m) ? (int)$m[1] . 'h' . (($m[2] ?? '00') !== '00' ? $m[2] : '') : ''; }

// ---- a edição da semana: [titulo, texto, html_do_corpo, n_destaques] ----
function sm_linhas(): array {
  global $URL; $hoje = date('Y-m-d'); $ate = date('Y-m-d', time() + 6 * 86400); $ate14 = date('Y-m-d', time() + 14 * 86400);
  $D = sm_acad(); $ev_url = fn($e) => $URL . 'e/' . $e['pg'] . '.html';
  // 1. destaques: a lista da página «A semana na ciência» (imprensa/semana.csv), sem o que já passou
  $dest = []; $f = @fopen(__DIR__ . '/../imprensa/semana.csv', 'r');
  if ($f) { $cab = null;
    while (($r = fgetcsv($f, 0, ';', '"', '')) !== false) {
      if ($cab === null) { $r[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$r[0]); $cab = $r; continue; }
      if (count($r) < count($cab)) continue; $x = array_combine($cab, array_slice($r, 0, count($cab)));
      if ($x['data'] < $hoje || $x['data'] > $ate) continue;
      $dest[] = [$x['tipo'], $x['data'], $x['titulo'], trim($x['instituicao'] . ($x['concelho'] ? ' · ' . $x['concelho'] : ''), ' ·'), $x['pagina_lykeion'], sm_hora($x['hora'])];
    }
    fclose($f);
  }
  // sem a lista (ou já quase toda passada): os eventos da semana, no máximo dois por instituição
  if (count($dest) < 5) { $dest = []; $por = [];
    foreach ($D['ev'] as $e) {
      if (!empty($e['so'])) continue;
      $dias = array_values(array_filter((array)$e['d'], fn($d) => $d >= $hoje && $d <= $ate)); if (!$dias) continue;
      $k = (string)($e['in'] ?: $e['l']); if (($por[$k] = ($por[$k] ?? 0) + 1) > 2) continue;
      $dest[] = ['', $dias[0], $e['n'], trim(($e['in'] ? sm_inst($e['in']) : $e['l']) . ' · ' . ($e['o'] ?? ''), ' ·'), $ev_url($e), sm_hora((string)($e['h'] ?? ''))];
    }
    usort($dest, fn($a, $b) => strcmp($a[1], $b[1])); $dest = array_slice($dest, 0, 12);
  }
  // 2. provas públicas dos próximos 7 dias (doutoramento primeiro)
  $prov = []; $n_ev = 0; $insts = [];
  foreach ($D['ev'] as $e) {
    $dias = array_values(array_filter((array)$e['d'], fn($d) => $d >= $hoje && $d <= $ate)); if (!$dias) continue;
    $n_ev++; if (!empty($e['in'])) $insts[$e['in']] = 1;
    if (empty($e['so'])) continue;
    $dout = stripos((string)$e['n'], 'doutor') !== false || stripos((string)$e['n'], 'agrega') !== false;
    $prov[] = [$dout ? 'Doutoramento' : 'Provas públicas', $dias[0], $e['n'], trim(($e['in'] ? sm_inst($e['in']) : $e['l']) . ' · ' . ($e['o'] ?? ''), ' ·'), $ev_url($e), sm_hora((string)($e['h'] ?? '')), $dout ? 0 : 1];
  }
  usort($prov, fn($a, $b) => ($a[6] <=> $b[6]) ?: strcmp($a[1], $b[1]));
  // no máximo 3 por dia, para mostrar a semana toda (e sem a mesma prova repetida de duas fontes)
  $n_prov = count($prov); $pd = []; $vistos = []; $sel = [];
  foreach ($prov as $p) { $k = mb_strtolower(preg_replace('/^.*? de (doutoramento|mestrado|agregação)( de| em)? /iu', '', preg_replace('/\s+[—–-].*$/u', '', $p[2])));
    if (isset($vistos[$k]) || ($pd[$p[1]] = ($pd[$p[1]] ?? 0) + 1) > 3) continue; $vistos[$k] = 1; $sel[] = $p; if (count($sel) >= 10) break; }
  $prov = $sel; usort($prov, fn($a, $b) => strcmp($a[1], $b[1]));
  // 3. prazos de bolsas, prémios e chamadas a fechar nas próximas duas semanas (só os de Portugal)
  $pz = []; $por_ent = [];
  foreach ((array)($D['pzs'] ?? []) as $r) {
    if (($r[2] ?? '') < $hoje || $r[2] > $ate14 || stripos((string)($r[6] ?? ''), 'oferta em') !== false || preg_match('/^(erratum|errata|corrigenda|notice|aviso de|adenda)/i', (string)$r[0])) continue;
    $ent = mb_strtolower((string)$r[1]); if (($por_ent[$ent] = ($por_ent[$ent] ?? 0) + 1) > 2) continue;
    $pz[] = ['Prazo', $r[2], $r[0], (string)$r[1], (string)$r[3], ''];
  }
  foreach ($D['ev'] as $e) { $p = (string)($e['pz'] ?? ''); if ($p < $hoje || $p > $ate14) continue;
    $pz[] = ['Chamada', $p, $e['n'], trim(($e['in'] ? sm_inst($e['in']) : $e['l']), ' ·'), $ev_url($e), '']; }
  usort($pz, fn($a, $b) => strcmp($a[1], $b[1]));
  return [$dest, $prov, array_slice($pz, 0, 8), $n_ev, count($insts), $n_prov];
}
function sm_tabela(array $linhas, string &$txt, bool $prazo = false): string {
  $tab = '';
  foreach ($linhas as $l) { [$rot, $d, $tit, $onde, $url, $hr] = $l; $t = strtotime($d);
    $txt .= '• ' . ($prazo ? 'até ' : '') . sm_dia($d) . ($hr ? " · $hr" : '') . " — $tit" . ($onde ? ", $onde" : '') . "\n  $url\n";
    $tab .= '<tr><td style="padding:10px 14px 10px 0;vertical-align:top;width:64px;font:400 26px/1 Georgia,serif;color:#1D2A23">' . (int)date('j', $t)
      . '<div style="font:500 11px/1.4 Menlo,monospace;color:#B4532A;text-transform:uppercase">' . SM_MES[(int)date('n', $t) - 1] . ' · ' . SM_SEM[(int)date('w', $t)] . '</div></td>'
      . '<td style="padding:10px 0;vertical-align:top">' . ($rot ? '<div style="font:500 12px/1.4 Menlo,monospace;color:#2F5D46">' . sm_h($prazo ? "$rot até " . sm_dia($d) : $rot) . '</div>' : '')
      . '<a href="' . sm_h($url) . '" style="font:600 17px/1.3 Georgia,serif;color:#1D2A23;text-decoration:none">' . sm_h($tit) . '</a>'
      . '<div style="font:14px/1.4 Arial,sans-serif;color:#5E6A62">' . sm_h($onde) . ($hr ? ' · ' . sm_h($hr) : '') . '</div></td></tr>';
  }
  return '<table cellpadding="0" cellspacing="0" style="width:100%">' . $tab . '</table>';
}
function sm_edicao(string $sair = ''): array {
  global $URL;
  [$dest, $prov, $pz, $n_ev, $n_inst, $n_prov] = sm_linhas();
  $a = time(); $b = time() + 6 * 86400;
  $janela = date('n', $a) === date('n', $b) ? (int)date('j', $a) . ' a ' . (int)date('j', $b) . ' ' . SM_MES[(int)date('n', $b) - 1] : (int)date('j', $a) . ' ' . SM_MES[(int)date('n', $a) - 1] . ' a ' . (int)date('j', $b) . ' ' . SM_MES[(int)date('n', $b) - 1];
  $titulo = "A semana na ciência · $janela";
  $intro = "Esta semana há $n_ev eventos de ciência no Lykeion, de $n_inst instituições" . ($n_prov ? ", e $n_prov provas públicas abertas a quem quiser assistir" : '') . '. Estes são os destaques.';
  $txt = "$titulo\n\n$intro\n\n"; $corpo = '';
  foreach ([['Destaques da semana', $dest, false], ['Provas públicas', $prov, false], ['Prazos a fechar', $pz, true]] as [$sub, $l, $p]) {
    if (!$l) continue; $txt .= "$sub\n"; $corpo .= '<h2 style="font:400 20px/1.3 Georgia,serif;margin:26px 0 4px;border-top:1px solid #DDD5C4;padding-top:16px">' . sm_h($sub) . '</h2>' . sm_tabela($l, $txt, $p); $txt .= "\n";
  }
  $mais = [['Toda a agenda da semana', $URL . '?quando=semana#resultados'], ['Todas as provas públicas', $URL . 'provas/'], ['Prazos de bolsas e prémios', $URL . 'prazos/']];
  $txt .= implode("\n", array_map(fn($m) => "$m[0]: $m[1]", $mais)) . "\n\nQuer só a sua área e as suas instituições? Entre com o seu email e siga-as: {$URL}conta.html#lykeion\n"
        . ($sair ? "Deixar de receber: $sair\n" : '') . "\nLykeion · O encontro da ciência · {$URL}\n";
  $corpo = '<p style="font-size:16px">' . sm_h($intro) . '</p>' . $corpo
    . '<p style="margin:26px 0 0">' . implode(' · ', array_map(fn($m) => '<a href="' . sm_h($m[1]) . '" style="color:#2F5D46">' . sm_h($m[0]) . '</a>', $mais)) . '</p>'
    . '<p style="margin:18px 0 0;padding:14px;background:#E8E2D3;border-radius:8px">Quer só a sua área e as suas instituições? <a href="' . sm_h($URL . 'conta.html#lykeion') . '" style="color:#1D2A23;font-weight:600">Entre com o seu email e siga-as</a>: passa a receber a versão à sua medida.</p>';
  $html = '<!doctype html><html lang="pt-PT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . sm_h($titulo) . '</title></head><body style="margin:0;background:#F3EFE6"><div style="max-width:600px;margin:0 auto;padding:24px 18px;font:15px/1.5 Arial,sans-serif;color:#1D2A23">'
    . '<div style="font:400 30px Georgia,serif"><a href="' . sm_h($URL) . '" style="color:#1D2A23;text-decoration:none;border-bottom:3px solid #B4532A">Lykeion</a></div>'
    . '<h1 style="font:400 24px/1.25 Georgia,serif;margin:18px 0 6px">' . sm_h($titulo) . '</h1>' . $corpo
    . '<p style="color:#5E6A62;font-size:12px;margin-top:30px">Recebe este email porque se inscreveu em «A semana na ciência», no Lykeion, a agenda da ciência em Portugal. Gratuito, sem publicidade. '
    . ($sair ? '<a href="' . sm_h($sair) . '" style="color:#5E6A62">Deixar de receber</a>' : '') . '</p></div></body></html>';
  return [$titulo, $txt, $html, count($dest) + count($prov)];
}

// ---- o envio de segunda, um lote por chamada ----
function semana_lote(): array {
  global $URL, $CFG;
  if ((int)date('N') !== 1) return ['nota' => 'só à segunda'];
  $fresca = date('Y-m-d', (int)@filemtime(__DIR__ . '/../imprensa/semana.csv')) === date('Y-m-d');
  if ((int)date('G') < ($fresca ? SEM_HORA : 11)) return ['nota' => 'ainda é cedo'];
  if (function_exists('ignore_user_abort')) ignore_user_abort(true);
  $sem = date('o-W'); $pdo = sm_bd();
  $sel = "FROM ly_semana s WHERE s.estado = 'ativo' AND NOT EXISTS (SELECT 1 FROM ly_semana_envios v WHERE v.inscrito_id = s.id AND v.semana = ?)";
  $q = $pdo->prepare("SELECT s.* $sel ORDER BY s.id LIMIT " . SEM_LOTE); $q->execute([$sem]); $lote = $q->fetchAll(PDO::FETCH_ASSOC);
  $env = 0; $erros = 0; $saltados = 0;
  $marca = $pdo->prepare('INSERT INTO ly_semana_envios (inscrito_id, semana, enviado_em) VALUES (?,?,?)');
  // quem tem conta e segue o Lykeion já recebe a versão à medida (conta/lykeion.php)
  try { $conta = $pdo->prepare("SELECT gostos FROM lg_utilizadores WHERE LOWER(email) = ? AND gostos LIKE '%\"lyk\":%'"); } catch (Throwable $x) { $conta = null; }
  foreach ($lote as $s) {
    try { $marca->execute([$s['id'], $sem, date('Y-m-d H:i:s')]); } catch (Throwable $x) { continue; }
    try { $g = false; if ($conta) { $conta->execute([mb_strtolower($s['email'])]); $g = $conta->fetchColumn(); } } catch (Throwable $x) { $g = false; }
    if ($g !== false && !preg_match('/"semanal":false/', (string)$g)) { $saltados++; continue; }
    $sair = $URL . 'conta/semana.php?sair=' . $s['tok'];
    [$titulo, $txt, $html, $n] = sm_edicao($sair);
    if (!$n) { $pdo->prepare('DELETE FROM ly_semana_envios WHERE semana = ?')->execute([$sem]); return ['nota' => 'a edição está vazia: não enviei']; }
    [$ok] = enviar_email($s['email'], $titulo, $txt, (string)($CFG['email_remetente'] ?? ''), 'Lykeion', $html,
                         "List-Unsubscribe: <$sair>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n");
    if ($ok) $env++; else { $erros++; $pdo->prepare('DELETE FROM ly_semana_envios WHERE inscrito_id = ? AND semana = ?')->execute([$s['id'], $sem]); break; }
  }
  $f = $pdo->prepare("SELECT COUNT(*) $sel"); $f->execute([$sem]);
  return ['enviados' => $env, 'saltados' => $saltados, 'erros' => $erros, 'faltam' => (int)$f->fetchColumn()];
}
if (defined('SEMANA_LIB')) return;  // incluído pelo inscrever.php: só as funções

// ---- páginas ----
function sm_pagina(string $titulo, string $corpo, int $codigo = 200): void {
  global $URL; http_response_code($codigo); header('Content-Type: text/html; charset=utf-8');
  exit('<!doctype html><html lang="pt-PT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . sm_h($titulo) . ' · Lykeion</title>'
    . '<link rel="icon" href="' . $URL . 'assets/marca/lykeion/icone.svg" type="image/svg+xml"><meta name="theme-color" content="#1F4E3D">'
    . '<link rel="stylesheet" href="' . $URL . 'assets/fontes.css"><link rel="stylesheet" href="' . $URL . 'assets/lagenda.css"><link rel="stylesheet" href="' . $URL . 'assets/lykeion.css"></head>'
    . '<body class="lyk"><header class="barra lyk-barra"><div class="mol bin"><a class="marca lyk-marca" href="' . $URL . '">' . (@file_get_contents(__DIR__ . '/../assets/marca/lykeion/cabecalho.svg') ?: 'Lykeion') . '</a></div></header>'
    . '<main><div class="mol" style="max-width:640px;padding-block:1.6rem 2.6rem"><h1>' . sm_h($titulo) . '</h1>' . $corpo . '</div></main></body></html>');
}
$quer_json = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
function sm_resposta(bool $ok, string $titulo, string $msg, int $codigo = 200): void {
  global $quer_json, $URL;
  if ($quer_json) { http_response_code($codigo); header('Content-Type: application/json; charset=utf-8'); exit(json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE)); }
  sm_pagina($titulo, '<p style="font-size:1.1rem">' . sm_h($msg) . '</p><p><a class="bt" href="' . sm_h($URL) . '">Voltar ao Lykeion</a> <a class="bt" href="' . sm_h($URL) . 'conta/semana.php?ver">Ver a edição desta semana</a></p>', $codigo);
}
function sm_ip(): string { return substr(hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '') . date('Y-m-d')), 0, 24); }

try {
  header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
  $post = $_SERVER['REQUEST_METHOD'] === 'POST';

  if (isset($_GET['correr'])) { header('Content-Type: application/json; charset=utf-8'); exit(json_encode(semana_lote(), JSON_UNESCAPED_UNICODE)); }

  if (isset($_GET['ver'])) { [, , $html] = sm_edicao(); header('Content-Type: text/html; charset=utf-8'); exit($html); }

  if (isset($_GET['estado'])) {
    header('Content-Type: application/json; charset=utf-8'); $pdo = sm_bd(); $c = [];
    foreach ($pdo->query('SELECT estado, COUNT(*) n FROM ly_semana GROUP BY estado')->fetchAll(PDO::FETCH_ASSOC) as $r) $c[$r['estado']] = (int)$r['n'];
    $q = $pdo->prepare('SELECT COUNT(*) FROM ly_semana_envios WHERE semana = ?'); $q->execute([date('o-W')]);
    $contas = 0; try { $contas = (int)$pdo->query("SELECT COUNT(*) FROM lg_utilizadores WHERE gostos LIKE '%\"lyk\":%' AND gostos NOT LIKE '%\"semanal\":false%'")->fetchColumn(); } catch (Throwable $e) {}
    exit(json_encode(['inscritos' => $c['ativo'] ?? 0, 'por_confirmar' => $c['pendente'] ?? 0, 'sairam' => $c['saiu'] ?? 0, 'enviados_esta_semana' => (int)$q->fetchColumn(),
                      'contas_com_versao_a_medida' => $contas, 'edicao' => sm_edicao()[0]], JSON_UNESCAPED_UNICODE));
  }

  if (isset($_GET['teste'])) {  // só para o email dos avisos do próprio Lykeion
    header('Content-Type: text/plain; charset=utf-8');
    $k = 'teste-' . date('Y-m-d'); $n = (int)sm_meta($k); if ($n >= 3) exit("Já mandei 3 testes hoje.\n");
    $para = (string)($CFG['email_avisos'] ?? $CFG['email_remetente'] ?? ''); if (!$para) exit("Sem email dos avisos no config.\n");
    [$titulo, $txt, $html] = sm_edicao($URL . 'conta/semana.php?sair=exemplo');
    [$ok, $erro] = enviar_email($para, "[exemplo] $titulo", $txt, '', 'Lykeion', $html);
    sm_meta($k, (string)($n + 1));
    exit($ok ? "Exemplo enviado para o email dos avisos do Lykeion.\n" : "Não consegui enviar: $erro\n");
  }

  if (isset($_GET['confirmar'])) {
    $tok = preg_replace('/[^a-f0-9]/', '', (string)$_GET['confirmar']);
    $q = sm_bd()->prepare('SELECT * FROM ly_semana WHERE tok = ?'); $q->execute([$tok]); $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s || $s['estado'] === 'saiu') sm_resposta(false, 'Ligação sem efeito', 'Esta ligação já não serve. Pode inscrever-se outra vez na página inicial do Lykeion.', 404);
    if ($s['estado'] === 'ativo') sm_resposta(true, 'Já está inscrito', 'A inscrição já estava confirmada. Recebe «A semana na ciência» à segunda de manhã.');
    if (!$post) sm_pagina('Confirmar a inscrição', '<p>Falta um clique para receber «A semana na ciência» em <b>' . sm_h($s['email']) . '</b>, todas as segundas de manhã.</p>'
      . '<form method="post"><button class="bt prim" type="submit">Confirmar a inscrição</button></form>');
    sm_bd()->prepare("UPDATE ly_semana SET estado = 'ativo', confirmado_em = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $s['id']]);
    sm_resposta(true, 'Inscrição confirmada', 'Está feito. A primeira «A semana na ciência» chega na próxima segunda-feira de manhã. Pode sair quando quiser, com a ligação no fim de cada email.');
  }

  if (isset($_GET['sair'])) {
    $tok = preg_replace('/[^a-f0-9]/', '', (string)$_GET['sair']);
    $q = sm_bd()->prepare('SELECT * FROM ly_semana WHERE tok = ?'); $q->execute([$tok]); $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s) sm_resposta(false, 'Ligação sem efeito', 'Não encontrei esta inscrição: talvez já tenha saído.', 404);
    if (!$post && $s['estado'] !== 'saiu') sm_pagina('Deixar de receber', '<p>Deixar de receber «A semana na ciência» em <b>' . sm_h($s['email']) . '</b>?</p>'
      . '<form method="post"><button class="bt prim" type="submit">Sim, deixar de receber</button></form>');
    sm_bd()->prepare("UPDATE ly_semana SET estado = 'saiu' WHERE id = ?")->execute([$s['id']]);
    if ($post && !isset($_POST['email']) && ($_POST['List-Unsubscribe'] ?? '') === 'One-Click') exit;
    sm_resposta(true, 'Feito', 'Deixou de receber «A semana na ciência». Pode voltar quando quiser, na página inicial do Lykeion.');
  }

  if ($post) {
    if (trim((string)($_POST['site'] ?? '')) !== '') sm_resposta(true, 'Veja o seu email', 'Mandámos-lhe um email para confirmar.');  // armadilha para robôs
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) sm_resposta(false, 'Email inválido', 'Esse email não parece certo. Volte atrás e escreva-o outra vez.', 400);
    $ip = sm_ip(); $pdo = sm_bd();
    $q = $pdo->prepare('SELECT COUNT(*) FROM ly_semana WHERE ip = ? AND criado_em >= ?'); $q->execute([$ip, date('Y-m-d')]);
    if ((int)$q->fetchColumn() >= SEM_MAX_IP) sm_resposta(false, 'Demasiadas inscrições', 'Recebemos demasiadas inscrições deste endereço hoje. Tente amanhã ou escreva para info@lykeion.pt.', 429);
    $q = $pdo->prepare('SELECT * FROM ly_semana WHERE email = ?'); $q->execute([$email]); $s = $q->fetch(PDO::FETCH_ASSOC);
    if ($s && $s['estado'] === 'ativo') sm_resposta(true, 'Já está inscrito', 'Este email já recebe «A semana na ciência». Chega à segunda de manhã.');
    if ($s && $s['estado'] === 'pendente' && $s['criado_em'] >= date('Y-m-d H:i:s', time() - 600)) sm_resposta(true, 'Veja o seu email', 'Já lhe mandámos o email de confirmação há pouco. Veja também no spam ou nas promoções.');
    $tok = bin2hex(random_bytes(16)); $origem = mb_substr(preg_replace('/[^a-z0-9\/._-]/i', '', (string)($_POST['origem'] ?? '')), 0, 60);
    if ($s) $pdo->prepare("UPDATE ly_semana SET tok = ?, estado = 'pendente', criado_em = ?, origem = ?, ip = ? WHERE id = ?")->execute([$tok, date('Y-m-d H:i:s'), $origem, $ip, $s['id']]);
    else $pdo->prepare("INSERT INTO ly_semana (email, tok, estado, criado_em, origem, ip) VALUES (?,?,'pendente',?,?,?)")->execute([$email, $tok, date('Y-m-d H:i:s'), $origem, $ip]);
    $lig = $URL . 'conta/semana.php?confirmar=' . $tok;
    [$ok] = enviar_email($email, 'Confirme: A semana na ciência', "Olá,\n\nPara receber «A semana na ciência» todas as segundas de manhã (os destaques da semana, as provas públicas e os prazos a fechar), confirme aqui:\n\n$lig\n\nSe não foi você que pediu, ignore este email: sem confirmar, não recebe nada.\n\nLykeion · O encontro da ciência\n{$URL}", '', 'Lykeion');
    if (!$ok) sm_resposta(false, 'Não conseguimos enviar', 'Não conseguimos mandar o email de confirmação agora. Tente daqui a pouco ou escreva para info@lykeion.pt.', 500);
    sm_resposta(true, 'Veja o seu email', "Mandámos um email para $email. Abra-o e carregue em «confirmar» para começar a receber «A semana na ciência». Se não o vir, procure no spam ou nas promoções.");
  }

  sm_pagina('A semana na ciência', '<p>Todas as segundas de manhã, por email: os destaques da ciência em Portugal nessa semana, as provas públicas e os prazos de bolsas e prémios a fechar. Gratuito, sem publicidade, sai quando quiser.</p>'
    . '<form method="post" class="lyk-semana-form"><input type="hidden" name="origem" value="semana.php"><input type="text" name="site" value="" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">'
    . '<label for="sm-email">O seu email</label> <input id="sm-email" type="email" name="email" required autocomplete="email" placeholder="nome@exemplo.pt" style="font:inherit;padding:.6rem .7rem;border:1px solid var(--linha);border-radius:8px;min-width:16rem"> '
    . '<button class="bt prim" type="submit">Receber à segunda</button></form>'
    . '<p class="sub"><a href="?ver">Ver a edição desta semana</a> · <a href="' . sm_h($URL) . 'privacidade.html">Privacidade</a>: guardamos só o seu email, para lhe mandar esta newsletter.</p>');
} catch (Throwable $e) {
  error_log('lykeion semana: ' . $e->getMessage()); http_response_code(500); echo 'Algo correu mal do nosso lado.';
}
