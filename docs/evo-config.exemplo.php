<?php
// Copie para /home/u176047149/domains/casarosasp.com.br/evo-config.php
// (um nível ACIMA do public_html — nunca dentro dele, nunca no GitHub).
return [
    'dns'   => 'COLE_AQUI_O_DNS',     // DNS da academia no EVO
    'token' => 'COLE_AQUI_O_TOKEN',   // token da filial "Site Casa Rosa" (só leitura de Activities)
    'idBranch' => null,               // número da filial, só se houver mais de uma unidade
    'gruposEncontros' => [],          // idGroupActivity do grupo "Encontros" (cursos, workshops, talks)
    'horaInicio' => 8,                // o robô só busca dados entre horaInicio e horaFim
    'horaFim' => 20,
    'horasSemanaSeguinte' => [8, 14], // horas em que também busca a semana seguinte
    'limiteDiario' => 40,             // trava: para de chamar a API depois disso no dia
];
