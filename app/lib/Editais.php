<?php
declare(strict_types=1);

/**
 * Editais de moeda social, distribuição de benefícios e benefícios sociais.
 *
 * Pesquisa diária (cron "editais") feita por três agentes, nesta ordem:
 * 1. EditaisColetor     — consulta PNCP, diários oficiais (Querido Diário) e Google Notícias;
 * 2. EditaisPesquisador — pesquisa na web com a OpenAI (web_search) em sites oficiais;
 * 3. EditaisAnalista    — confere cada item, descarta o que não é do tema, classifica,
 *                         resume em linguagem direta e publica.
 */
final class Editais
{
    public const CATEGORIES = [
        'moeda-social'            => 'Moeda social',
        'vale-alimentacao'        => 'Vale-alimentação',
        'distribuicao-beneficios' => 'Distribuição de benefícios',
        'beneficios-sociais'      => 'Benefícios sociais',
    ];

    public const TYPES = [
        'edital'         => 'Edital',
        'chamamento'     => 'Chamamento público',
        'credenciamento' => 'Credenciamento',
        'licitacao'      => 'Licitação',
        'dispensa'       => 'Contratação direta',
        'contrato'       => 'Contrato ou aditivo',
        'projeto-lei'    => 'Projeto de lei',
        'lei'            => 'Lei',
        'decreto'        => 'Decreto',
        'inscricoes'     => 'Inscrições abertas',
        'anuncio'        => 'Anúncio oficial',
        'outro'          => 'Publicação oficial',
    ];

    public const STATUS = [
        'novo'       => 'Aguardando análise',
        'publicado'  => 'Publicado',
        'revisar'    => 'Revisar',
        'descartado' => 'Descartado',
        'duplicado'  => 'Duplicado',
    ];

    /**
     * Itens à espera do agente de análise: os novos e os marcados para reanálise
     * (analyzed_at nulo). Na reanálise o item mantém o status atual, então o que
     * já está publicado continua visível até a nova decisão.
     */
    public const PENDING = "(status = 'novo' OR analyzed_at IS NULL)";

    /** Termos do tema: itens do PNCP e da imprensa sem nenhum deles nem chegam à análise. */
    private const THEME = [
        'moeda social', 'moedas sociais', 'moeda local', 'moeda digital', 'moeda própria', 'moeda municipal',
        'banco comunitário', 'bancos comunitários', 'banco social', 'banco municipal', 'banco popular',
        'economia solidária', 'mumbuca', 'arariboia', 'renda básica', 'renda mínima', 'transferência de renda',
        'benefício eventual', 'benefícios eventuais', 'benefício social', 'benefícios sociais', 'cartão benefício',
        'cartão-benefício', 'cartão alimentação', 'cartão-alimentação', 'cartão social', 'cesta básica', 'cestas básicas',
        'auxílio alimentação', 'auxílio-alimentação', 'auxílio emergencial', 'auxílio financeiro', 'auxílio municipal',
        'bolsa família', 'cadúnico', 'cadastro único', 'voucher', 'programa social', 'programa municipal de renda',
        'vale-alimentação', 'vale alimentação', 'vale-refeição', 'vale refeição', 'cartão refeição', 'cartão-refeição',
        'auxílio-refeição', 'auxílio refeição', 'alimentação e refeição', 'benefício alimentação', 'pat - programa de alimentação',
    ];

    public static function onTheme(string $text): bool
    {
        $hay = mb_strtolower($text);
        foreach (self::THEME as $t) {
            if (str_contains($hay, $t)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Versão das regras de análise. Ao mudar as regras, aumente o número: os itens
     * dos últimos 60 dias (exceto os fixados) são analisados de novo uma vez,
     * sem sair do ar enquanto aguardam.
     */
    private const RULES_VERSION = 6;

    private static function reprocessIfRulesChanged(): void
    {
        if ((int) Db::setting('editais_rules') >= self::RULES_VERSION) {
            return;
        }
        // Os descartados que não tiverem termos do tema voltam a ser descartados sem custo de IA
        Db::run("UPDATE editais SET analyzed_at = NULL WHERE pinned = 0 AND created_at > ? AND status <> 'novo'", [time() - 60 * 86400]);
        Db::setting('editais_rules', (string) self::RULES_VERSION);
    }

    public static function due(): bool
    {
        return (int) (Db::setting('editais_last_run') ?? 0) < self::slot();
    }

    /** Início do ciclo diário em vigor: hoje às editais.run_hour, ou ontem, se ainda não chegou a hora. */
    private static function slot(): int
    {
        $slot = strtotime('today ' . (int) cfg('editais.run_hour', 7) . ':00');
        return time() < $slot ? $slot - 86400 : $slot;
    }

    /**
     * Executa os três agentes de uma vez (cron e botão do painel).
     * Cada fonte falha de forma isolada, sem interromper as demais.
     */
    public static function run(bool $force = false): array
    {
        if (!$force && self::paused()) {
            return ['ok' => false, 'msg' => 'Pesquisa pausada no painel.'];
        }
        if (!$force && !self::due()) {
            return ['ok' => false, 'msg' => 'A pesquisa de hoje já foi feita.'];
        }
        if (self::locked()) {
            return ['ok' => false, 'msg' => 'Uma pesquisa já está em andamento.'];
        }
        return self::withLock(function () {
            $first = !Db::value('SELECT id FROM editais LIMIT 1');
            $sources = self::collect();
            if (self::researchEnabled()) {
                $sources['web'] = self::research();
            }
            // Na primeira execução o acúmulo dos últimos meses é analisado de uma vez
            $analysis = self::analyze($first ? 400 : (int) cfg('editais.max_analyze', 80));
            $found = array_sum(array_column($sources, 'novos'));
            $msg = "Pesquisa concluída: $found itens novos encontrados, {$analysis['analisados']} analisados, {$analysis['publicados']} publicados, {$analysis['revisar']} para revisar.";
            log_line('editais', $msg);
            return ['ok' => true, 'msg' => $msg, 'fontes' => $sources, 'analise' => $analysis];
        });
    }

    /**
     * Contingência sem cron, chamada depois que a página já foi entregue ao visitante.
     * Pela web o tempo de execução é limitado, então cada visita faz uma única etapa:
     * coleta, pesquisa na web ou um lote de análise.
     */
    public static function step(): void
    {
        if (self::paused() || self::locked()) {
            return;
        }
        $webDue = self::researchEnabled() && (int) Db::setting('editais_last_web') < self::slot();
        $webJob = (string) Db::setting('editais_web_job');
        $analysisDue = time() - (int) Db::setting('editais_last_analysis') > 120
            && ((int) Db::setting('editais_rules') < self::RULES_VERSION || Db::value('SELECT id FROM editais WHERE ' . self::PENDING . ' LIMIT 1'));
        $queue = json_decode((string) Db::setting('editais_queue'), true);
        match (true) {
            !empty($queue['units']) => self::withLock(fn() => self::collectSlice($queue)),
            self::due() => self::withLock(fn() => self::startCollect()),
            $webJob !== '' && time() - (int) Db::setting('editais_web_poll') > 60 => self::withLock(fn() => self::pollResearch($webJob)),
            $webDue => self::withLock(fn() => self::startResearch()),
            (bool) $analysisDue => self::withLock(fn() => self::analyze(15)),
            default => null,
        };
    }

    /** Agente de coleta. A data de execução é gravada antes: se o processo cair, não repete em seguida. */
    private static function collect(): array
    {
        Db::setting('editais_last_run', (string) time());
        $first = !Db::value('SELECT id FROM editais LIMIT 1');
        $since = time() - cfg($first ? 'editais.first_run_days' : 'editais.lookback_days', 10) * 86400;
        $sources = EditaisColetor::run($since);
        self::saveStatus(fn($st) => ['fontes' => $sources + array_intersect_key($st['fontes'] ?? [], ['web' => 1])] + $st);
        return $sources;
    }

    /** Pela web: monta a fila de consultas da coleta. */
    private static function startCollect(): void
    {
        Db::setting('editais_last_run', (string) time());
        $first = !Db::value('SELECT id FROM editais LIMIT 1');
        $since = time() - cfg($first ? 'editais.first_run_days' : 'editais.lookback_days', 10) * 86400;
        Db::setting('editais_queue', json_encode(['since' => $since, 'units' => EditaisColetor::units(), 'fontes' => []], JSON_UNESCAPED_UNICODE));
    }

    /** Pela web: executa consultas da fila por até 25 segundos; o restante fica para a próxima visita. */
    private static function collectSlice(array $queue): void
    {
        $start = microtime(true);
        while ($queue['units'] && microtime(true) - $start < 25) {
            [$src, $term] = array_shift($queue['units']);
            $queue['fontes'][$src] = EditaisColetor::merge($queue['fontes'][$src] ?? null, EditaisColetor::query($src, (int) $queue['since'], [$term]));
            Db::setting('editais_queue', json_encode($queue, JSON_UNESCAPED_UNICODE));
        }
        if (!$queue['units']) {
            Db::setting('editais_queue', '');
            $sources = $queue['fontes'];
            log_line('editais', 'Coleta em etapas: ' . json_encode($sources, JSON_UNESCAPED_UNICODE));
            self::saveStatus(fn($st) => ['fontes' => $sources + array_intersect_key($st['fontes'] ?? [], ['web' => 1])] + $st);
        }
    }

    /** Botão do painel: agenda coleta e pesquisa na web, que rodam em etapas nas próximas visitas. */
    /** Pausa no painel: suspende a coleta, a pesquisa na web e a análise; o que já foi publicado continua no ar. */
    public static function paused(): bool
    {
        return (string) Db::setting('editais_paused') !== '' && (string) Db::setting('editais_paused') !== '0';
    }

    public static function togglePause(): string
    {
        if (self::paused()) {
            Db::setting('editais_paused', '0');
            return 'Pesquisa retomada. A próxima roda a partir das ' . (int) cfg('editais.run_hour', 7) . 'h.';
        }
        Db::setting('editais_paused', (string) time());
        Db::setting('editais_queue', '');
        return 'Pesquisa pausada. Os editais publicados continuam na página.';
    }

    public static function schedule(): string
    {
        Db::setting('editais_last_run', '0');
        Db::setting('editais_lock', '0');
        Db::setting('editais_queue', '');
        if (self::researchEnabled() && !Db::setting('editais_web_job')) {
            Db::setting('editais_last_web', '0');
        }
        return 'Pesquisa agendada. Ela roda em etapas curtas a cada visita ao site (inclusive neste painel) e termina em alguns minutos. Recarregue esta página para acompanhar.';
    }

    private static function researchEnabled(): bool
    {
        return cfg('editais.web_research', true) && Ai::enabled();
    }

    /** Agente de pesquisa na web. */
    private static function research(): array
    {
        Db::setting('editais_last_web', (string) time());
        $r = EditaisPesquisador::run(self::researchDays());
        log_line('editais', 'Pesquisa web: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        self::saveStatus(function ($st) use ($r) {
            $st['fontes']['web'] = $r;
            return $st;
        });
        return $r;
    }

    private static function researchDays(): int
    {
        return Db::value("SELECT id FROM editais WHERE source = 'Pesquisa web' LIMIT 1") ? (int) cfg('editais.lookback_days', 10) : 60;
    }

    /** Pela web: inicia a pesquisa em segundo plano na OpenAI. */
    private static function startResearch(): void
    {
        Db::setting('editais_last_web', (string) time());
        $id = EditaisPesquisador::start(self::researchDays());
        Db::setting('editais_web_job', $id);
        Db::setting('editais_web_poll', (string) time());
        log_line('editais', "Pesquisa web iniciada em segundo plano: $id");
    }

    /** Pela web: busca o resultado da pesquisa em segundo plano, se já terminou. */
    private static function pollResearch(string $id): void
    {
        Db::setting('editais_web_poll', (string) time());
        $r = EditaisPesquisador::poll($id, self::researchDays());
        $started = (int) Db::setting('editais_last_web');
        if ($r === null && time() - $started < 3 * 3600) {
            return;   // ainda rodando
        }
        $r ??= ['ok' => false, 'encontrados' => 0, 'novos' => 0, 'erro' => 'Pesquisa em segundo plano não terminou em 3 horas.'];
        Db::setting('editais_web_job', '');
        log_line('editais', 'Pesquisa web: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        self::saveStatus(function ($st) use ($r) {
            $st['fontes']['web'] = $r;
            return $st;
        });
    }

    /** Agente de análise, seguido da limpeza e do aviso ao IndexNow. */
    private static function analyze(int $max): array
    {
        Db::setting('editais_last_analysis', (string) time());
        self::reprocessIfRulesChanged();
        $r = EditaisAnalista::run($max);
        // Descartados e duplicados ficam 90 dias para auditoria e depois são apagados
        Db::run("DELETE FROM editais WHERE status IN ('descartado','duplicado') AND created_at < ?", [time() - 90 * 86400]);
        if ($r['publicados']) {
            Seo::indexNow([url('/editais', true)]);
        }
        if ($r['analisados'] || !empty($r['erro'])) {
            log_line('editais', 'Análise: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
            self::saveStatus(fn($st) => ['analise' => $r] + $st);
        }
        return $r;
    }

    private static function saveStatus(callable $change): void
    {
        $st = json_decode((string) Db::setting('editais_status'), true) ?: [];
        Db::setting('editais_status', json_encode(['ts' => time()] + $change($st), JSON_UNESCAPED_UNICODE));
    }

    private static function locked(): bool
    {
        $lock = (int) (Db::setting('editais_lock') ?? 0);
        return $lock && time() - $lock < 900;
    }

    private static function withLock(callable $fn): mixed
    {
        Db::setting('editais_lock', (string) time());
        if (PHP_SAPI !== 'cli') {
            ignore_user_abort(true);
            @set_time_limit(600);
        }
        try {
            return $fn();
        } catch (Throwable $e) {
            log_line('editais', 'ERRO: ' . $e->getMessage());
            return ['ok' => false, 'msg' => $e->getMessage()];
        } finally {
            Db::setting('editais_lock', '0');
        }
    }

    /** Registra um item encontrado por um agente. Retorna false se já existia. */
    public static function add(array $c): bool
    {
        $url = trim((string) ($c['url'] ?? ''));
        $title = trim(preg_replace('/\s+/', ' ', (string) ($c['title'] ?? '')));
        if ($title === '' || !preg_match('#^https?://#i', $url)) {
            return false;
        }
        $guid = hash('sha256', $c['guid'] ?? self::normalizeUrl($url));
        if (Db::value('SELECT id FROM editais WHERE guid = ?', [$guid])) {
            return false;
        }
        $uf = strtoupper(trim((string) ($c['uf'] ?? '')));
        Db::insert('editais', [
            'guid' => $guid,
            'status' => 'novo',
            'title' => mb_substr($title, 0, 400),
            'orgao' => mb_substr(trim((string) ($c['orgao'] ?? '')), 0, 255),
            'municipio' => mb_substr(trim((string) ($c['municipio'] ?? '')), 0, 150),
            'uf' => in_array($uf, ufs(), true) ? $uf : '',
            'tipo' => mb_substr((string) ($c['tipo'] ?? ''), 0, 40),
            'trecho' => mb_substr(trim((string) ($c['trecho'] ?? '')), 0, 4000),
            'url' => mb_substr($url, 0, 1000),
            'source' => mb_substr((string) ($c['source'] ?? ''), 0, 60),
            'published_at' => (int) ($c['published_at'] ?? 0) ?: time(),
            'deadline_at' => (int) ($c['deadline_at'] ?? 0) ?: null,
            'valor' => (float) ($c['valor'] ?? 0) ?: null,
            'created_at' => time(),
        ]);
        return true;
    }

    /** Filtros públicos: categoria, uf, abertos (prazo ainda não vencido). */
    private static function where(array $f): array
    {
        $w = ["status = 'publicado'"];
        $p = [];
        if (!empty($f['categoria']) && isset(self::CATEGORIES[$f['categoria']])) {
            $w[] = 'categoria = ?';
            $p[] = $f['categoria'];
        }
        if (!empty($f['uf']) && in_array($f['uf'], ufs(), true)) {
            $w[] = 'uf = ?';
            $p[] = $f['uf'];
        }
        if (!empty($f['abertos'])) {
            $w[] = 'deadline_at >= ?';
            $p[] = strtotime('today');
        }
        return [implode(' AND ', $w), $p];
    }

    public static function latest(int $limit = 20, array $f = [], int $offset = 0): array
    {
        [$w, $p] = self::where($f);
        return Db::all("SELECT * FROM editais WHERE $w ORDER BY pinned DESC, published_at DESC LIMIT $limit OFFSET $offset", $p);
    }

    public static function count(array $f = []): int
    {
        [$w, $p] = self::where($f);
        return (int) Db::value("SELECT COUNT(*) FROM editais WHERE $w", $p);
    }

    /** Estados com ao menos um item publicado (para o filtro). */
    public static function states(): array
    {
        return array_column(Db::all("SELECT uf, COUNT(*) n FROM editais WHERE status = 'publicado' AND uf <> '' GROUP BY uf ORDER BY uf"), 'n', 'uf');
    }

    public static function normalizeUrl(string $url): string
    {
        $u = strtolower(preg_replace('#^https?://(www\.)?#i', '', trim($url)));
        $u = preg_replace('/[?&](utm_[a-z]+|fbclid|gclid)=[^&]*/', '', $u);
        return rtrim($u, '/?&');
    }

    /** Converte datas em formatos variados (ISO, dd/mm/aaaa) para timestamp. */
    public static function toTs(mixed $v): ?int
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $ts = strtotime($v);
        return $ts && $ts > 946684800 ? $ts : null;
    }
}
