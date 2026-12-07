#!/usr/bin/env bash
# Testa o robô da EVO com as fixtures (sem rede, sem token).
# Uso: bash tests/test-sync.sh
set -euo pipefail
raiz="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/dominio/public_html"
cp -r "$raiz/site/_sync" "$tmp/dominio/public_html/_sync"
s="$tmp/dominio/public_html/_sync/evo-sync.php"
cfg="$tmp/cfg.php"; printf "<?php return ['gruposEncontros'=>[5]];" > "$cfg"
falhou=0; ok(){ echo "ok   $1"; }; ruim(){ echo "FALHOU $1"; falhou=1; }
chk(){ if python3 -I -c "import json,sys;g=json.load(open('$tmp/dominio/public_html/data/grade.json'));sys.exit(0 if ($2) else 1)"; then ok "$1"; else ruim "$1"; fi; }

# 1) fora da janela de horário: não grava nada
php "$s" --config="$cfg" --fixture="$raiz/tests/fixtures" --now="2026-12-07 06:00"
[ ! -e "$tmp/dominio/public_html/data/grade.json" ] && ok "fora da janela não grava" || ruim "fora da janela não grava"

# 2) segunda 7/12 às 10h
php "$s" --config="$cfg" --fixture="$raiz/tests/fixtures" --now="2026-12-07 10:00" 2>/dev/null
chk "grava grade.json" "g['versao']==1 and len(g['aulas'])>0"
chk "só os 14 dias a partir de hoje" "min(a['data'] for a in g['aulas'])>='2026-12-07' and max(a['data'] for a in g['aulas'])<'2026-12-21'"
chk "sessão encerrada (status 3) some" "not any(a['data']=='2026-12-07' and a['inicio']=='09:00' for a in g['aulas'])"
chk "só o primeiro nome, com maiúscula" "all(' ' not in a['professora'] for a in g['aulas']) and any(a['professora']=='Marisa' for a in g['aulas'])"
chk "cancelada marcada" "any(a['situacao']=='cancelada' and a['tecnica']=='Aquarela' for a in g['aulas'])"
chk "lotada com vagas 0" "all(a['vagas']==0 for a in g['aulas'] if a['situacao']=='lotada') and any(a['situacao']=='lotada' for a in g['aulas'])"
chk "encontro pelo grupo" "[a['tecnica'] for a in g['aulas'] if a['tipo']=='encontro']==['Talk: o tempo das mãos']"
chk "descrição sem HTML" "g['descricoes']['Aquarela']=='Pintura com água e pigmento.'"
chk "nenhum campo além dos públicos" "all(set(a)=={'id','tipo','data','inicio','fim','tecnica','professora','vagas','situacao'} for a in g['aulas'])"
chk "ordenado por data e hora" "[(a['data'],a['inicio']) for a in g['aulas']]==sorted((a['data'],a['inicio']) for a in g['aulas'])"

# 3) às 15h, aula das 14h às 17h de hoje ainda aparece; a das 9h às 12h não
php "$s" --config="$cfg" --fixture="$raiz/tests/fixtures" --now="2026-12-07 15:00" 2>/dev/null
chk "aula em andamento fica, encerrada sai" "any(a['data']=='2026-12-07' and a['inicio']=='14:00' for a in g['aulas']) and not any(a['data']=='2026-12-07' and a['fim']<='15:00' for a in g['aulas'])"

# 4) semana vazia não apaga a anterior (sem --force)
mkdir -p "$tmp/vazia"; echo '[]' > "$tmp/vazia/2026-12-06.json"; echo '[]' > "$tmp/vazia/2026-12-13.json"
antes=$(python3 -I -c "import json;print(len(json.load(open('$tmp/dominio/public_html/data/grade.json'))['aulas']))")
php "$s" --config="$cfg" --fixture="$tmp/vazia" --now="2026-12-07 16:00" 2>/dev/null
depois=$(python3 -I -c "import json;print(len(json.load(open('$tmp/dominio/public_html/data/grade.json'))['aulas']))")
[ "$depois" -gt 0 ] && ok "semana vazia mantém a anterior ($antes → $depois)" || ruim "semana vazia mantém a anterior"
php "$s" --config="$cfg" --fixture="$tmp/vazia" --now="2026-12-07 16:00" --force 2>/dev/null
chk "--force aceita semana vazia (casa fechada)" "len(g['aulas'])==0"

# 5) pela web, recusa
out=$(php-cgi -f "$s" 2>/dev/null | head -1 || true)
grep -q "Require all denied" "$raiz/site/_sync/.htaccess" && ok ".htaccess bloqueia a pasta" || ruim ".htaccess bloqueia a pasta"
grep -q "PHP_SAPI !== 'cli'" "$s" && ok "script só roda pela linha de comando" || ruim "script só roda pela linha de comando"

# 6) log gravado
ls "$tmp/dominio/public_html/_sync/log/"sync-2026-12.log >/dev/null 2>&1 && ok "log mensal gravado" || ruim "log mensal gravado"
# 7) caminho HTTP real contra um servidor falso da EVO
log="$tmp/mock.log"; python3 -I "$raiz/tests/mock_evo.py" 8799 "$raiz/tests/fixtures" "$log" & mock=$!; sleep 1
rm -rf "$tmp/dominio/public_html/data" "$tmp/dominio/public_html/_sync/estado.json"
printf "<?php return ['dns'=>'casarosa','token'=>'tok-certo','apiBase'=>'http://127.0.0.1:8799','limiteDiario'=>3];" > "$tmp/http.php"
php "$s" --config="$tmp/http.php" --now="2026-12-07 08:00" 2>/dev/null
chk "via HTTP: grava a grade" "len(g['aulas'])>20"
python3 -I -c "import json;L=[json.loads(l) for l in open('$log')];assert [l['q']['date'][0] for l in L]==['2026-12-06','2026-12-13'];assert all(l['path']=='/api/v1/activities/schedule' and l['q']['showFullWeek']==['true'] for l in L)" && ok "via HTTP: 2 chamadas certas às 8h (semana atual e seguinte)" || ruim "via HTTP: chamadas às 8h"
php "$s" --config="$tmp/http.php" --now="2026-12-07 09:00" 2>/dev/null
[ "$(wc -l < "$log")" -eq 3 ] && ok "via HTTP: às 9h só a semana atual" || ruim "via HTTP: às 9h só a semana atual"
php "$s" --config="$tmp/http.php" --now="2026-12-07 10:00" 2>/dev/null || true
[ "$(wc -l < "$log")" -eq 3 ] && ok "via HTTP: trava diária impede a 4ª chamada" || ruim "via HTTP: trava diária"
grep -q "limite diário" "$tmp/dominio/public_html/_sync/log/sync-2026-12.log" && ok "via HTTP: trava registrada no log" || ruim "via HTTP: trava no log"
printf "<?php return ['dns'=>'casarosa','token'=>'errado','apiBase'=>'http://127.0.0.1:8799'];" > "$tmp/ruim.php"
php "$s" --config="$tmp/ruim.php" --now="2026-12-08 11:00" 2>/dev/null && ruim "token errado deve falhar" || true
chk "via HTTP: token errado mantém a grade anterior" "len(g['aulas'])>20"
grep -q "HTTP 401" "$tmp/dominio/public_html/_sync/log/sync-2026-12.log" && ok "via HTTP: erro 401 no log" || ruim "via HTTP: erro 401 no log"
! grep -rq "tok-certo" "$tmp/dominio/public_html/data" "$tmp/dominio/public_html/_sync/log" && ok "token não aparece em nenhum arquivo gerado" || ruim "token vazou"
kill $mock
exit $falhou
