<?php
/**
 * Morse Exchange — 200 AI investors (traders only).
 *
 *  - AI investors never found, own or launch companies and have no login.
 *  - They buy and sell small amounts, vote on shareholder votes and bet in
 *    "Price Bets" rounds.
 *  - Their money lives only in zx_ai_investors.coins. Nothing here ever writes
 *    profiles.coins or zx_users.grad_coins, except the real player's own stake
 *    and payout in Price Bets, which go through zxChangeCoins and are zero-sum
 *    between real players.
 *  - Activity is driven by a lazy tick on bootstrap (page loads and the 2.5 s
 *    poll), guarded by a MySQL lock and a minimum interval, so it works on
 *    Plesk/IIS without cron and stops when nobody is looking.
 */

declare(strict_types=1);

const ZX_AI_COUNT = 200;
const ZX_AI_START_COINS = 1000000000;      // play money, AI-only
const ZX_AI_TICK_SECONDS = 4;              // at most one AI step every 4 s
const ZX_AI_COMPANY_TRADE_GAP = 20;        // seconds between AI trades in one company
const ZX_AI_MAX_SHARES = 3;                // AI order size 1-3 shares
const ZX_AI_IMPACT_SCALE = 0.5;            // AI orders move price half as much as player orders
const ZX_AI_VOTE_WEIGHT = 1;               // each AI vote counts 1 vote
const ZX_AI_VOTES_PER_PROPOSAL = 40;       // at most 40 AI votes on one proposal
const ZX_BET_ROUND_SECONDS = 600;          // 10-minute Price Bets rounds
const ZX_BET_MIN = 1;
const ZX_BET_MAX = 1000;

function zxAiEnsureSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_ai_investors (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(40) NOT NULL,
          style VARCHAR(16) NOT NULL DEFAULT 'balanced',
          coins BIGINT NOT NULL DEFAULT 0,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY zx_uq_ai_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_ai_holdings (
          ai_id INT UNSIGNED NOT NULL,
          company_id VARCHAR(48) NOT NULL,
          shares INT UNSIGNED NOT NULL DEFAULT 0,
          avg_cost DECIMAL(18, 2) NOT NULL DEFAULT 0.00,
          PRIMARY KEY (ai_id, company_id),
          CONSTRAINT zx_fk_aih_ai FOREIGN KEY (ai_id) REFERENCES zx_ai_investors (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_aih_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_ai_activity (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          ai_id INT UNSIGNED NOT NULL,
          company_id VARCHAR(48) NOT NULL,
          kind ENUM('buy', 'sell', 'vote', 'bet') NOT NULL,
          shares INT UNSIGNED NOT NULL DEFAULT 0,
          price DECIMAL(18, 2) NOT NULL DEFAULT 0.00,
          coins DECIMAL(18, 2) NOT NULL DEFAULT 0.00,
          detail VARCHAR(160) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY zx_idx_aiact_company (company_id, id),
          CONSTRAINT zx_fk_aiact_ai FOREIGN KEY (ai_id) REFERENCES zx_ai_investors (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_aiact_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_ai_votes (
          proposal_id VARCHAR(48) NOT NULL,
          ai_id INT UNSIGNED NOT NULL,
          option_idx TINYINT UNSIGNED NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (proposal_id, ai_id),
          CONSTRAINT zx_fk_aiv_proposal FOREIGN KEY (proposal_id) REFERENCES zx_proposals (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_aiv_ai FOREIGN KEY (ai_id) REFERENCES zx_ai_investors (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_bet_rounds (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          company_id VARCHAR(48) NOT NULL,
          start_price DECIMAL(18, 2) NOT NULL,
          end_price DECIMAL(18, 2) NULL,
          opens_at DATETIME NOT NULL,
          closes_at DATETIME NOT NULL,
          status ENUM('open', 'settled') NOT NULL DEFAULT 'open',
          result ENUM('up', 'down', 'flat') NULL,
          KEY zx_idx_rounds_company (company_id, status),
          CONSTRAINT zx_fk_rounds_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS zx_bets (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          round_id BIGINT UNSIGNED NOT NULL,
          user_id BIGINT UNSIGNED NULL,
          ai_id INT UNSIGNED NULL,
          account_type VARCHAR(16) NULL,
          pick ENUM('up', 'down') NOT NULL,
          stake INT UNSIGNED NOT NULL,
          payout INT UNSIGNED NOT NULL DEFAULT 0,
          status ENUM('open', 'won', 'lost', 'refund') NOT NULL DEFAULT 'open',
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY zx_uq_bets_user (round_id, user_id),
          UNIQUE KEY zx_uq_bets_ai (round_id, ai_id),
          CONSTRAINT zx_fk_bets_round FOREIGN KEY (round_id) REFERENCES zx_bet_rounds (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_bets_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_bets_ai FOREIGN KEY (ai_id) REFERENCES zx_ai_investors (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $count = (int) $pdo->query('SELECT COUNT(*) FROM zx_ai_investors')->fetchColumn();
    if ($count < ZX_AI_COUNT) {
        zxAiSeed($pdo);
    }
}

/** 200 varied, original display names (no real people or celebrities). */
function zxAiNames(): array
{
    $first = [
        'Adaeze', 'Mateo', 'Priya', 'Kenji', 'Amara', 'Lucas', 'Mei', 'Omar', 'Sofia', 'Tariq',
        'Ingrid', 'Diego', 'Aisha', 'Hiro', 'Leila', 'Mateus', 'Zola', 'Ravi', 'Nadia', 'Soren',
        'Fatima', 'Andres', 'Yuki', 'Chinwe', 'Elias', 'Marisol', 'Karim', 'Anika', 'Tomas', 'Layla',
        'Bjorn', 'Camila', 'Idris', 'Hana', 'Rafael', 'Noor', 'Emiko', 'Jamal', 'Valeria', 'Kofi',
    ];
    $last = ['Okafor', 'Rivera', 'Sharma', 'Tanaka', 'Mensah', 'Silva', 'Chen', 'Haddad', 'Novak', 'Karim',
        'Lindqvist', 'Morales', 'Bello', 'Sato', 'Nasser', 'Costa', 'Dube', 'Patel', 'Petrova', 'Berg',
        'Zahra', 'Vargas', 'Nakamura', 'Eze', 'Fischer', 'Ortega', 'Aziz', 'Rao', 'Kowalski', 'Mansour',
        'Halvorsen', 'Reyes', 'Musa', 'Kobayashi', 'Alvarez', 'Farouk', 'Watanabe', 'Osei', 'Castillo', 'Boateng'];
    $names = [];
    // Latin-square pairing gives 200 unique full names.
    for ($i = 0; $i < 5; $i++) {
        for ($j = 0; $j < 40; $j++) {
            $names[] = $first[$j] . ' ' . $last[($j + $i * 7 + $i) % 40];
        }
    }
    return array_values(array_unique($names));
}

function zxAiSeed(PDO $pdo): void
{
    $styles = ['balanced', 'momentum', 'value', 'cautious'];
    $ins = $pdo->prepare('INSERT IGNORE INTO zx_ai_investors (name, style, coins) VALUES (?, ?, ?)');
    $i = 0;
    foreach (zxAiNames() as $n) {
        if ($i >= ZX_AI_COUNT) {
            break;
        }
        $ins->execute([$n, $styles[$i % 4], ZX_AI_START_COINS]);
        $i++;
    }
}

function zxAiLog(PDO $pdo, int $aiId, string $companyId, string $kind, int $shares, float $price, float $coins, ?string $detail): void
{
    $pdo->prepare('INSERT INTO zx_ai_activity (ai_id, company_id, kind, shares, price, coins, detail) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$aiId, $companyId, $kind, $shares, $price, $coins, $detail]);
}

/** Lazy tick: runs at most once every ZX_AI_TICK_SECONDS, one runner at a time. */
function zxAiMaybeTick(PDO $pdo): void
{
    try {
        zxAiEnsureSchema($pdo);
        $got = (int) $pdo->query("SELECT GET_LOCK('zx_ai_tick', 0)")->fetchColumn();
        if ($got !== 1) {
            return;
        }
        try {
            $last = $pdo->query("SELECT v FROM zx_meta WHERE k = 'ai_last_tick'")->fetchColumn();
            $now = time();
            if ($last !== false && $now - (int) $last < ZX_AI_TICK_SECONDS) {
                return;
            }
            $pdo->prepare("INSERT INTO zx_meta (k, v) VALUES ('ai_last_tick', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([(string) $now]);
            zxBetSettleDue($pdo);
            zxBetEnsureRounds($pdo);
            zxAiStep($pdo);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('zx_ai_tick')");
        }
    } catch (Throwable $e) {
        error_log('[Morse Exchange AI] ' . $e->getMessage());
    }
}

function zxAiStep(PDO $pdo): void
{
    $companies = $pdo->query('SELECT id, current_price, ipo_price FROM zx_companies')->fetchAll();
    if (!$companies) {
        return;
    }
    $ai = $pdo->query('SELECT id, style, coins FROM zx_ai_investors ORDER BY RAND() LIMIT 1')->fetch();
    if (!$ai) {
        return;
    }
    $roll = mt_rand(1, 100);
    if ($roll <= 70) {
        zxAiTrade($pdo, $ai, $companies);
    } elseif ($roll <= 85) {
        if (!zxAiVote($pdo, $ai)) {
            zxAiTrade($pdo, $ai, $companies);
        }
    } else {
        if (!zxAiBet($pdo, $ai, $companies)) {
            zxAiTrade($pdo, $ai, $companies);
        }
    }
}

function zxAiTrade(PDO $pdo, array $ai, array $companies): void
{
    // Prefer companies that have not had an AI trade very recently.
    shuffle($companies);
    $pick = null;
    foreach ($companies as $c) {
        $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM zx_ai_activity WHERE company_id = ? AND kind IN ('buy', 'sell')");
        $st->execute([$c['id']]);
        $ago = $st->fetchColumn();
        if ($ago === null || $ago === false || (int) $ago >= ZX_AI_COMPANY_TRADE_GAP) {
            $pick = $c;
            break;
        }
    }
    if ($pick === null) {
        return;
    }
    $companyId = (string) $pick['id'];

    $pdo->beginTransaction();
    try {
        $cStmt = $pdo->prepare('SELECT current_price, ipo_price FROM zx_companies WHERE id = ? FOR UPDATE');
        $cStmt->execute([$companyId]);
        $cRow = $cStmt->fetch();
        $price = (float) $cRow['current_price'];
        $ipo = max(0.25, (float) $cRow['ipo_price']);

        $hStmt = $pdo->prepare('SELECT shares, avg_cost FROM zx_ai_holdings WHERE ai_id = ? AND company_id = ? FOR UPDATE');
        $hStmt->execute([(int) $ai['id'], $companyId]);
        $h = $hStmt->fetch();
        $held = $h ? (int) $h['shares'] : 0;

        // Recent drift over the last ~10 minutes decides the lean; AI lean against big moves
        // (buy dips, sell rallies) plus some randomness, so prices do not trend only one way.
        $refStmt = $pdo->prepare('SELECT close_price FROM zx_candles WHERE company_id = ? AND ts_ms <= ? ORDER BY ts_ms DESC, id DESC LIMIT 1');
        $refStmt->execute([$companyId, (int) round(microtime(true) * 1000) - 600000]);
        $ref = $refStmt->fetchColumn();
        $ref = $ref === false ? $price : (float) $ref;
        $drift = $ref > 0 ? ($price / $ref - 1.0) : 0.0;

        $buyProb = 0.5;
        if ($drift > 0.03) {
            $buyProb = 0.3;
        } elseif ($drift < -0.03) {
            $buyProb = 0.7;
        }
        if ($price > $ipo * 1.5) {
            $buyProb -= 0.1;
        }
        $side = (mt_rand(1, 100) <= (int) round($buyProb * 100)) ? 'buy' : 'sell';
        // Most AI investors hold nothing in a given company, so a sell is placed by a
        // random AI that does hold shares there (still AI-only coins).
        $sellerId = (int) $ai['id'];
        if ($side === 'sell' && $held <= 0) {
            $hs = $pdo->prepare('SELECT ai_id, shares, avg_cost FROM zx_ai_holdings WHERE company_id = ? AND shares > 0 ORDER BY RAND() LIMIT 1 FOR UPDATE');
            $hs->execute([$companyId]);
            $h2 = $hs->fetch();
            if ($h2) {
                $sellerId = (int) $h2['ai_id'];
                $held = (int) $h2['shares'];
                $h = $h2;
            } else {
                $side = 'buy';
            }
        }
        $actorId = $side === 'sell' ? $sellerId : (int) $ai['id'];
        $qty = mt_rand(1, ZX_AI_MAX_SHARES);
        if ($side === 'sell') {
            $qty = min($qty, $held);
        }

        $coinsStmt = $pdo->prepare('SELECT coins FROM zx_ai_investors WHERE id = ? FOR UPDATE');
        $coinsStmt->execute([$actorId]);
        $aiCoins = (int) $coinsStmt->fetchColumn();

        $impact = min(0.055, 0.004 + $qty * 0.0012) * ZX_AI_IMPACT_SCALE;
        $signed = zxLimitImpactToBand($pdo, $companyId, $price, $side === 'buy' ? $impact : -$impact);
        $impact = abs($signed);
        if ($side === 'buy' && $signed < 0) {
            $impact = 0.0;
        }
        if ($side === 'sell' && $signed > 0) {
            $impact = 0.0;
        }
        $fill = $side === 'buy' ? max(0.25, round($price * (1 + $impact), 2)) : max(0.25, round($price * (1 - $impact), 2));
        $total = $side === 'buy' ? (int) ceil(round($qty * $fill, 2)) : (int) floor(round($qty * $fill, 2));

        if ($side === 'buy') {
            if ($total > $aiCoins) {
                $pdo->rollBack();
                return;
            }
            $pdo->prepare('UPDATE zx_ai_investors SET coins = coins - ? WHERE id = ?')->execute([$total, $actorId]);
            $newShares = $held + $qty;
            $avg = $h ? (float) $h['avg_cost'] : 0.0;
            $newAvg = round((($held * $avg) + $total) / max(1, $newShares), 2);
            $pdo->prepare('INSERT INTO zx_ai_holdings (ai_id, company_id, shares, avg_cost) VALUES (?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE shares = VALUES(shares), avg_cost = VALUES(avg_cost)')
                ->execute([$actorId, $companyId, $newShares, $newAvg]);
            recordPriceTick($pdo, $companyId, $price, $impact, $qty * 4);
        } else {
            if ($qty < 1) {
                $pdo->rollBack();
                return;
            }
            $pdo->prepare('UPDATE zx_ai_investors SET coins = coins + ? WHERE id = ?')->execute([$total, $actorId]);
            $left = $held - $qty;
            if ($left <= 0) {
                $pdo->prepare('DELETE FROM zx_ai_holdings WHERE ai_id = ? AND company_id = ?')->execute([$actorId, $companyId]);
            } else {
                $pdo->prepare('UPDATE zx_ai_holdings SET shares = ? WHERE ai_id = ? AND company_id = ?')->execute([$left, $actorId, $companyId]);
            }
            recordPriceTick($pdo, $companyId, $price, -$impact, $qty * 4);
        }
        zxAiLog($pdo, $actorId, $companyId, $side, $qty, $fill, $total, null);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Morse Exchange AI trade] ' . $e->getMessage());
    }
}

function zxAiVote(PDO $pdo, array $ai): bool
{
    $props = $pdo->query('SELECT id, company_id, option_a_label, option_b_label FROM zx_proposals ORDER BY created_at DESC LIMIT 30')->fetchAll();
    shuffle($props);
    foreach ($props as $p) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM zx_ai_votes WHERE proposal_id = ?');
        $st->execute([$p['id']]);
        if ((int) $st->fetchColumn() >= ZX_AI_VOTES_PER_PROPOSAL) {
            continue;
        }
        $st = $pdo->prepare('SELECT 1 FROM zx_ai_votes WHERE proposal_id = ? AND ai_id = ?');
        $st->execute([$p['id'], (int) $ai['id']]);
        if ($st->fetchColumn()) {
            continue;
        }
        $opt = mt_rand(0, 1);
        $pdo->prepare('INSERT INTO zx_ai_votes (proposal_id, ai_id, option_idx) VALUES (?, ?, ?)')->execute([$p['id'], (int) $ai['id'], $opt]);
        $col = $opt === 0 ? 'option_a_votes' : 'option_b_votes';
        $pdo->prepare("UPDATE zx_proposals SET {$col} = {$col} + ? WHERE id = ?")->execute([ZX_AI_VOTE_WEIGHT, $p['id']]);
        $label = $opt === 0 ? (string) $p['option_a_label'] : (string) $p['option_b_label'];
        zxAiLog($pdo, (int) $ai['id'], (string) $p['company_id'], 'vote', ZX_AI_VOTE_WEIGHT, 0, 0, mb_substr($label, 0, 150));
        return true;
    }
    return false;
}

/* ---------------------------------------------------------------------------
   PRICE BETS
   Each company has a 10-minute round. Bet UP or DOWN on whether the price will
   be higher or lower when the round closes.
   Real players: pari-mutuel and zero-sum. The real stakes on the losing side
   are shared by the real winners in proportion to their stakes (rounding down).
   If no real player backed the winning side, or the price did not move, every
   real stake is refunded. AI bets use AI-only coins and are never part of the
   real players' pool, so AI can never pay coins to or take coins from players.
--------------------------------------------------------------------------- */

function zxBetEnsureRounds(PDO $pdo): void
{
    $companies = $pdo->query('SELECT id, current_price FROM zx_companies')->fetchAll();
    $open = $pdo->prepare("SELECT id FROM zx_bet_rounds WHERE company_id = ? AND status = 'open' LIMIT 1");
    $ins = $pdo->prepare("INSERT INTO zx_bet_rounds (company_id, start_price, opens_at, closes_at) VALUES (?, ?, NOW(), NOW() + INTERVAL " . ZX_BET_ROUND_SECONDS . " SECOND)");
    foreach ($companies as $c) {
        $open->execute([$c['id']]);
        if (!$open->fetchColumn()) {
            $ins->execute([$c['id'], (float) $c['current_price']]);
        }
    }
}

function zxBetSettleDue(PDO $pdo): void
{
    $due = $pdo->query("SELECT id FROM zx_bet_rounds WHERE status = 'open' AND closes_at <= NOW()")->fetchAll();
    foreach ($due as $d) {
        zxBetSettleRound($pdo, (int) $d['id']);
    }
}

function zxBetSettleRound(PDO $pdo, int $roundId): void
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM zx_bet_rounds WHERE id = ? FOR UPDATE');
        $st->execute([$roundId]);
        $r = $st->fetch();
        if (!$r || $r['status'] !== 'open') {
            $pdo->rollBack();
            return;
        }
        $pStmt = $pdo->prepare('SELECT current_price FROM zx_companies WHERE id = ?');
        $pStmt->execute([$r['company_id']]);
        $end = (float) $pStmt->fetchColumn();
        $start = (float) $r['start_price'];
        $result = $end > $start ? 'up' : ($end < $start ? 'down' : 'flat');

        $bStmt = $pdo->prepare('SELECT b.*, u.morse_user_id FROM zx_bets b LEFT JOIN zx_users u ON u.id = b.user_id WHERE b.round_id = ? FOR UPDATE');
        $bStmt->execute([$roundId]);
        $bets = $bStmt->fetchAll();

        $realWin = 0;
        $realLose = 0;
        $aiWin = 0;
        $aiLose = 0;
        foreach ($bets as $b) {
            $isAi = $b['ai_id'] !== null;
            $won = $result !== 'flat' && $b['pick'] === $result;
            if ($isAi) {
                $won ? $aiWin += (int) $b['stake'] : $aiLose += (int) $b['stake'];
            } else {
                $won ? $realWin += (int) $b['stake'] : $realLose += (int) $b['stake'];
            }
        }

        foreach ($bets as $b) {
            $stake = (int) $b['stake'];
            $isAi = $b['ai_id'] !== null;
            $won = $result !== 'flat' && $b['pick'] === $result;
            if ($isAi) {
                if ($result === 'flat' || $aiWin === 0) {
                    $payout = $stake;
                    $status = 'refund';
                } elseif ($won) {
                    $payout = $stake + (int) floor($stake * $aiLose / $aiWin);
                    $status = 'won';
                } else {
                    $payout = 0;
                    $status = 'lost';
                }
                if ($payout > 0) {
                    $pdo->prepare('UPDATE zx_ai_investors SET coins = coins + ? WHERE id = ?')->execute([$payout, (int) $b['ai_id']]);
                }
            } else {
                if ($result === 'flat' || $realWin === 0) {
                    $payout = $stake;
                    $status = 'refund';
                } elseif ($won) {
                    $payout = $stake + (int) floor($stake * $realLose / $realWin);
                    $status = 'won';
                } else {
                    $payout = 0;
                    $status = 'lost';
                }
                if ($payout > 0 && $b['user_id'] !== null) {
                    zxChangeCoins($pdo, [
                        'id' => (int) $b['user_id'],
                        'morse_user_id' => (string) $b['morse_user_id'],
                        'account_type' => $b['account_type'],
                    ], $payout, $status === 'refund' ? 'bet_refund' : 'bet_win', 'round_' . $roundId);
                }
            }
            $pdo->prepare('UPDATE zx_bets SET payout = ?, status = ? WHERE id = ?')->execute([$payout, $status, (int) $b['id']]);
        }

        $pdo->prepare("UPDATE zx_bet_rounds SET status = 'settled', end_price = ?, result = ? WHERE id = ?")->execute([$end, $result, $roundId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Morse Exchange bets] ' . $e->getMessage());
    }
}

function zxAiBet(PDO $pdo, array $ai, array $companies): bool
{
    $c = $companies[array_rand($companies)];
    $st = $pdo->prepare("SELECT id, start_price FROM zx_bet_rounds WHERE company_id = ? AND status = 'open' AND closes_at > NOW() LIMIT 1");
    $st->execute([$c['id']]);
    $round = $st->fetch();
    if (!$round) {
        return false;
    }
    $st = $pdo->prepare('SELECT 1 FROM zx_bets WHERE round_id = ? AND ai_id = ?');
    $st->execute([(int) $round['id'], (int) $ai['id']]);
    if ($st->fetchColumn()) {
        return false;
    }
    $stake = [5, 10, 15, 20, 25, 40][mt_rand(0, 5)];
    $coinsStmt = $pdo->prepare('SELECT coins FROM zx_ai_investors WHERE id = ?');
    $coinsStmt->execute([(int) $ai['id']]);
    if ((int) $coinsStmt->fetchColumn() < $stake) {
        return false;
    }
    $price = (float) $c['current_price'];
    $start = (float) $round['start_price'];
    // Lean with the move so far, with noise.
    $pick = $price >= $start ? 'up' : 'down';
    if (mt_rand(1, 100) <= 35) {
        $pick = $pick === 'up' ? 'down' : 'up';
    }
    $pdo->prepare('UPDATE zx_ai_investors SET coins = coins - ? WHERE id = ?')->execute([$stake, (int) $ai['id']]);
    $pdo->prepare('INSERT INTO zx_bets (round_id, ai_id, pick, stake) VALUES (?, ?, ?, ?)')->execute([(int) $round['id'], (int) $ai['id'], $pick, $stake]);
    zxAiLog($pdo, (int) $ai['id'], (string) $c['id'], 'bet', 0, $price, $stake, $pick);
    return true;
}

/** Real player places a Price Bet. Stake is taken from their own balance. */
function zxBetPlace(PDO $pdo, array $user, string $companyId, string $pick, int $stake): array
{
    if ($pick !== 'up' && $pick !== 'down') {
        return [400, ['error' => 'Pick UP or DOWN.']];
    }
    if ($stake < ZX_BET_MIN || $stake > ZX_BET_MAX) {
        return [400, ['error' => 'Bet between ' . ZX_BET_MIN . ' and ' . number_format(ZX_BET_MAX) . ' Morse Coins.']];
    }
    zxAiEnsureSchema($pdo);
    zxBetSettleDue($pdo);
    zxBetEnsureRounds($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id FROM zx_bet_rounds WHERE company_id = ? AND status = 'open' AND closes_at > NOW() ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $st->execute([$companyId]);
        $roundId = $st->fetchColumn();
        if (!$roundId) {
            $pdo->rollBack();
            return [409, ['error' => 'This round just closed. Try the next one.']];
        }
        $st = $pdo->prepare('SELECT 1 FROM zx_bets WHERE round_id = ? AND user_id = ?');
        $st->execute([(int) $roundId, $user['id']]);
        if ($st->fetchColumn()) {
            $pdo->rollBack();
            return [409, ['error' => 'You already have a bet in this round.']];
        }
        if (!zxChangeCoins($pdo, $user, -$stake, 'bet_stake', 'round_' . (int) $roundId)) {
            $pdo->rollBack();
            return [400, ['error' => zxNoFundsMessage($user, $stake)]];
        }
        $pdo->prepare('INSERT INTO zx_bets (round_id, user_id, account_type, pick, stake) VALUES (?, ?, ?, ?, ?)')
            ->execute([(int) $roundId, $user['id'], ($user['account_type'] ?? null) === 'graduated' ? 'graduated' : 'junior', $pick, $stake]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Morse Exchange bet place] ' . $e->getMessage());
        return [500, ['error' => 'Bet failed. Please try again.']];
    }
    return [200, ['ok' => true]];
}

/** Activity feed, bet rounds and AI summary for the payload. */
function zxAiPayload(PDO $pdo, ?int $userId): array
{
    try {
        zxAiEnsureSchema($pdo);
        $feed = [];
        $rows = $pdo->query(
            "SELECT a.id, a.company_id, a.kind, a.shares, a.price, a.coins, a.detail, UNIX_TIMESTAMP(a.created_at) AS ts, i.name
             FROM zx_ai_activity a JOIN zx_ai_investors i ON i.id = a.ai_id ORDER BY a.id DESC LIMIT 40"
        )->fetchAll();
        foreach ($rows as $r) {
            $feed[] = [
                'id' => 'ai' . $r['id'],
                'companyId' => (string) $r['company_id'],
                'name' => (string) $r['name'],
                'isAi' => true,
                'kind' => (string) $r['kind'],
                'shares' => (int) $r['shares'],
                'price' => (float) $r['price'],
                'coins' => (float) $r['coins'],
                'detail' => $r['detail'],
                'ts' => (int) $r['ts'] * 1000,
            ];
        }
        $rows = $pdo->query(
            "SELECT t.id, t.company_id, t.side, t.shares, t.unit_price, t.total_coins, UNIX_TIMESTAMP(t.created_at) AS ts, u.name
             FROM zx_trades t JOIN zx_users u ON u.id = t.user_id ORDER BY t.id DESC LIMIT 40"
        )->fetchAll();
        foreach ($rows as $r) {
            $feed[] = [
                'id' => 't' . $r['id'],
                'companyId' => (string) $r['company_id'],
                'name' => (string) $r['name'],
                'isAi' => false,
                'kind' => (string) $r['side'],
                'shares' => (int) $r['shares'],
                'price' => (float) $r['unit_price'],
                'coins' => (float) $r['total_coins'],
                'detail' => null,
                'ts' => (int) $r['ts'] * 1000,
            ];
        }
        usort($feed, static fn(array $a, array $b): int => $b['ts'] <=> $a['ts']);
        $feed = array_slice($feed, 0, 40);

        $rounds = [];
        $rRows = $pdo->query("SELECT id, company_id, start_price, closes_at, TIMESTAMPDIFF(SECOND, NOW(), closes_at) AS secs_left FROM zx_bet_rounds WHERE status = 'open'")->fetchAll();
        $sumStmt = $pdo->prepare(
            "SELECT pick, SUM(CASE WHEN ai_id IS NULL THEN stake ELSE 0 END) AS real_stake,
                    SUM(CASE WHEN ai_id IS NULL THEN 1 ELSE 0 END) AS real_count,
                    SUM(CASE WHEN ai_id IS NOT NULL THEN 1 ELSE 0 END) AS ai_count
             FROM zx_bets WHERE round_id = ? GROUP BY pick"
        );
        $myStmt = $pdo->prepare('SELECT pick, stake FROM zx_bets WHERE round_id = ? AND user_id = ?');
        foreach ($rRows as $r) {
            $sumStmt->execute([(int) $r['id']]);
            $pools = ['up' => ['realStake' => 0, 'realCount' => 0, 'aiCount' => 0], 'down' => ['realStake' => 0, 'realCount' => 0, 'aiCount' => 0]];
            foreach ($sumStmt->fetchAll() as $s) {
                $pools[(string) $s['pick']] = ['realStake' => (int) $s['real_stake'], 'realCount' => (int) $s['real_count'], 'aiCount' => (int) $s['ai_count']];
            }
            $mine = null;
            if ($userId !== null) {
                $myStmt->execute([(int) $r['id'], $userId]);
                $m = $myStmt->fetch();
                if ($m) {
                    $mine = ['pick' => (string) $m['pick'], 'stake' => (int) $m['stake']];
                }
            }
            $rounds[(string) $r['company_id']] = [
                'id' => (int) $r['id'],
                'startPrice' => (float) $r['start_price'],
                'secondsLeft' => max(0, (int) $r['secs_left']),
                'pools' => $pools,
                'myBet' => $mine,
            ];
        }

        $myResults = [];
        if ($userId !== null) {
            $st = $pdo->prepare(
                "SELECT b.pick, b.stake, b.payout, b.status, r.company_id, r.result
                 FROM zx_bets b JOIN zx_bet_rounds r ON r.id = b.round_id
                 WHERE b.user_id = ? AND b.status <> 'open' ORDER BY b.id DESC LIMIT 5"
            );
            $st->execute([$userId]);
            foreach ($st->fetchAll() as $m) {
                $myResults[] = ['companyId' => (string) $m['company_id'], 'pick' => (string) $m['pick'], 'stake' => (int) $m['stake'], 'payout' => (int) $m['payout'], 'status' => (string) $m['status'], 'result' => (string) $m['result']];
            }
        }

        $aiCount = (int) $pdo->query('SELECT COUNT(*) FROM zx_ai_investors')->fetchColumn();
        $investors = $pdo->query('SELECT name, style FROM zx_ai_investors ORDER BY id LIMIT 200')->fetchAll();

        return [
            'activity' => $feed,
            'betRounds' => $rounds,
            'myBetResults' => $myResults,
            'aiInvestors' => ['count' => $aiCount, 'list' => array_map(static fn(array $i): array => ['name' => (string) $i['name'], 'style' => (string) $i['style']], $investors)],
        ];
    } catch (Throwable $e) {
        error_log('[Morse Exchange AI payload] ' . $e->getMessage());
        return ['activity' => [], 'betRounds' => new stdClass(), 'myBetResults' => [], 'aiInvestors' => ['count' => 0, 'list' => []]];
    }
}
