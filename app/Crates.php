<?php
declare(strict_types=1);

/**
 * Distribution: stock received, followed and sold by the crate.
 *
 * A crate is a container with a number of heads (chickens, packs) and a weight that is different every time,
 * so a crate is never a fixed number of kilos. Items keep their stock in their base unit (kilos or packs); the
 * crate unit of an item's U/M set is marked "variable", and every crate received in it is kept here with its own
 * number, heads, kilos, production date and expiry date.
 *
 *  - Receiving in crates (Receive Items, Receive Items and Enter Bills, Enter Bills, Write Checks, the Pick-Up
 *    Supplier Items page) records one crate per row typed; the line's quantity is the total kilos of its crates.
 *  - Selling (Create Invoices, Enter Sales Receipts, the POS Register) takes crates chosen on the line: whole crates
 *    when the line is in crates, or kilos taken out of a crate when the line is in kilos (12.87 kg crate, 6 kg sold:
 *    6.87 kg stay in it; once the rest is sold the crate is finished and leaves the list).
 *  - Stock received in crates is sold by the crate: kilos sold without a crate can only come from loose stock
 *    (stock received in kilos, or crates converted to kilos). Converting a crate to kilos stops following it.
 *  - Moving crates to another site moves the crate with the stock (an inventory transfer is recorded).
 *  - v3: Adjust Quantity/Value on Hand adjusts crate by crate: the user types each crate's new weight (and the loose
 *    stock's), so the crates keep their own weights. An adjustment that names no crate may only change loose stock.
 *  - v4: loose stock is put into crates (kilos to crates, packs to sacks: whatever the item's container unit is) on
 *    Dispatch Inventory, as the stock leaves, or on Convert Kilos to Crates. The user picks the production / expiry
 *    group the kilos come from and types each crate's weight (a "dispatch figure", 1330 = 13.30 kg); the quantity on
 *    hand stays the same, the crates take the dates of the group, and from then on the stock is followed crate by crate.
 *  - Anything else that takes stock out without naming a crate (builds, processing, supplier returns, batch invoices,
 *    counts) takes loose stock first, then the oldest crates, so the crates never add up to more than what is on
 *    hand. Those are kept as "taken automatically" in each crate's history.
 *
 * Every change is tied to the transaction that made it, so editing, voiding or deleting a transaction puts its
 * crates back exactly as they were.
 */
final class Crates
{
    public const EPS = 0.00005;

    /** transaction types whose lines may bring crates in, and types whose lines may take crates out */
    public const IN_TYPES = ['item_receipt', 'bill', 'check'];
    public const OUT_TYPES = ['invoice', 'sales_receipt', 'pos_sale'];

    /**
     * v2: what a crate chosen on a line is recorded as: sold (sales), shrinkage (an inventory adjustment, as the
     * shrinkage of an Inventory Transfer Closing) or shortage (a shortage charged to an employee).
     */
    public const OUT_KINDS = ['inventory_adjustment' => 'shrink', 'shortage_charge' => 'shortage'];
    /**
     * the movements that take kilos out of a crate, and the ones a document chose itself (line by line).
     * v3: 'adjust' is a crate adjusted on Adjust Quantity/Value on Hand: its qty is what the adjustment took out of the
     * crate, negative when it put kilos back in (never above what the crate came in with).
     */
    public const TAKE_KINDS = ['sale', 'auto', 'shrink', 'shortage', 'adjust'];
    public const CHOSEN_KINDS = ['sale', 'transfer', 'shrink', 'shortage', 'adjust'];

    /** "'sale','auto',..." for an SQL IN list */
    private static function sqlKinds(array $kinds): string
    {
        return "'" . implode("','", $kinds) . "'";
    }

    /** The movement kind of crates chosen on a document of this type */
    public static function outKind(string $txnType): string
    {
        return self::OUT_KINDS[$txnType] ?? 'sale';
    }

    private static array $ready = [];
    private static array $unitCache = [];
    private static array $itemCache = [];

    public static function ready(): bool
    {
        $db = DB::databaseName();
        if (!isset(self::$ready[$db])) {
            try {
                DB::value('SELECT COUNT(*) FROM crates WHERE 1 = 0');
                DB::value('SELECT COUNT(*) FROM crate_movements WHERE 1 = 0');
                DB::value('SELECT COUNT(is_variable) FROM uom_units WHERE 1 = 0');
                DB::value('SELECT COUNT(crate_count) FROM transaction_lines WHERE 1 = 0');
                self::$ready[$db] = true;
            } catch (Throwable $e) {
                self::$ready[$db] = false;
            }
        }
        return self::$ready[$db];
    }

    public static function flush(): void
    {
        self::$unitCache = [];
        self::$itemCache = [];
    }

    // ------------------------------------------------------------------ units and items

    /** The unit is a crate (a container holding no fixed number of base units) */
    public static function isCrateUnit(?int $uomId): bool
    {
        if (!$uomId || !self::ready()) {
            return false;
        }
        if (!array_key_exists($uomId, self::$unitCache)) {
            self::$unitCache[$uomId] = (int)DB::value('SELECT is_variable FROM uom_units WHERE id = :id', ['id' => $uomId]) === 1;
        }
        return self::$unitCache[$uomId];
    }

    /** The crate unit of an item (its U/M set has a variable unit), or null */
    public static function crateUnit(?int $itemId): ?array
    {
        if (!$itemId || !self::ready()) {
            return null;
        }
        if (!array_key_exists($itemId, self::$itemCache)) {
            self::$itemCache[$itemId] = DB::row(
                "SELECT u.id, u.code, u.name, s.base_unit FROM items i JOIN uom_units u ON u.set_id = i.uom_set_id JOIN uom_sets s ON s.id = u.set_id
                  WHERE i.id = :i AND u.is_variable = 1 AND i.item_type IN ('inventory','assembly') ORDER BY u.sort_order, u.id LIMIT 1",
                ['i' => $itemId]
            );
        }
        return self::$itemCache[$itemId];
    }

    /** item id => [unit id, unit code, base unit] for the items of a list that can be kept in crates (one query) */
    public static function crateItems(array $itemIds = []): array
    {
        if (!self::ready()) {
            return [];
        }
        $sql = "SELECT i.id AS item_id, u.id, u.code, u.name, s.base_unit FROM items i JOIN uom_units u ON u.set_id = i.uom_set_id JOIN uom_sets s ON s.id = u.set_id
                 WHERE u.is_variable = 1 AND i.item_type IN ('inventory','assembly')";
        $p = [];
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if ($itemIds) {
            [$in, $p] = DB::in('ci', $itemIds);
            $sql .= " AND i.id IN $in";
        }
        $out = [];
        foreach (DB::all($sql . ' ORDER BY u.sort_order, u.id', $p) as $r) {
            // v14: what the screens call the container: "Crate" / "Crates", "Sack" / "Sacks" (the name of the unit)
            $one = self::wordOf((string)$r['name'], (string)$r['code']);
            $out[(int)$r['item_id']] ??= ['unit_id' => (int)$r['id'], 'code' => $r['code'], 'base' => $r['base_unit'], 'one' => $one, 'many' => self::plural($one)];
        }
        return $out;
    }

    /** The base unit of an item ("kg", "pack") */
    public static function baseUnit(int $itemId): string
    {
        $u = DB::value('SELECT s.base_unit FROM items i LEFT JOIN uom_sets s ON s.id = i.uom_set_id WHERE i.id = :i', ['i' => $itemId]);
        return (string)($u ?: (DB::value('SELECT unit FROM items WHERE id = :i', ['i' => $itemId]) ?: 'kg'));
    }

    /** Next crate number suggested (numbers can be typed over: crates usually carry their own painted number) */
    public static function peekNo(): string
    {
        $row = DB::row("SELECT prefix, next_no FROM sequences WHERE seq_key = 'crate'");
        if (!$row) {
            return '1';
        }
        return $row['prefix'] . $row['next_no'];
    }

    /** Takes the next crate number, and moves the counter past a number typed by hand */
    public static function takeNo(?string $typed = null): string
    {
        if (!DB::value("SELECT 1 FROM sequences WHERE seq_key = 'crate'")) {
            DB::insert('sequences', ['seq_key' => 'crate', 'prefix' => '', 'next_no' => 1, 'pad' => 1]);
        }
        $typed = trim((string)$typed);
        if ($typed !== '') {
            if (ctype_digit($typed)) {
                DB::run("UPDATE sequences SET next_no = GREATEST(next_no, :n) WHERE seq_key = 'crate'", ['n' => (int)$typed + 1]);
            }
            return mb_substr($typed, 0, 30);
        }
        $row = DB::row("SELECT prefix, next_no FROM sequences WHERE seq_key = 'crate' FOR UPDATE");
        DB::run("UPDATE sequences SET next_no = next_no + 1 WHERE seq_key = 'crate'");
        return $row['prefix'] . $row['next_no'];
    }

    // ------------------------------------------------------------------ crates on hand

    /**
     * Open crates of an item at a site, oldest dates first. With $txnId the crates (and the kilos) that transaction
     * itself took are counted back in, so a document being edited still sees what it took.
     */
    public static function open(int $itemId, int $siteId, ?int $txnId = null): array
    {
        $rows = DB::all(
            "SELECT c.*, v.name AS vendor_name FROM crates c LEFT JOIN vendors v ON v.id = c.vendor_id
              WHERE c.item_id = :i AND c.site_id = :s AND (c.status = 'open'" . ($txnId ? ' OR c.id IN (SELECT m.crate_id FROM crate_movements m WHERE m.txn_id = :t1)' : '') . ")
              ORDER BY (c.expiry_date IS NULL), c.expiry_date, c.received_date, c.id",
            ['i' => $itemId, 's' => $siteId] + ($txnId ? ['t1' => $txnId] : [])
        );
        $back = $txnId ? self::takenBy($txnId) : [];
        // v15: the crates the document itself sent away from this site (a dispatch being edited) are still its to send
        if ($txnId) {
            $have = array_flip(array_map(fn($r) => (int)$r['id'], $rows));
            $moved = array_values(array_filter(self::movedBy($txnId, $siteId, $itemId), fn($r) => !isset($have[(int)$r['id']])));
            if ($moved) {
                $rows = array_merge($rows, $moved);
                usort($rows, fn($a, $b) => [$a['expiry_date'] === null || $a['expiry_date'] === '', (string)$a['expiry_date'], (string)$a['received_date'], (int)$a['id']]
                    <=> [$b['expiry_date'] === null || $b['expiry_date'] === '', (string)$b['expiry_date'], (string)$b['received_date'], (int)$b['id']]);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'converted' && empty($r['moved_by_txn'])) {
                continue;
            }
            $left = round((float)$r['qty_left'] + ($back[(int)$r['id']] ?? 0.0), 4);
            if ($left <= self::EPS) {
                continue;
            }
            $r['qty_left'] = $left;
            $out[] = $r;
        }
        return $out;
    }

    // ------------------------------------------------------------------ v16: a crate with two (or more) dates

    private static array $partsReady = [];
    private static array $partsCache = [];
    /** the document being saved (Txn::save), and what its lines took from each crate so far, for shares() */
    private static ?int $sharingTxn = null;
    private static array $sharingRun = [];

    /** The table of the date groups of a crate is there (migration 2027_07_12) */
    public static function partsReady(): bool
    {
        $db = DB::databaseName();
        if (!isset(self::$partsReady[$db])) {
            try {
                DB::value('SELECT COUNT(*) FROM crate_parts WHERE 1 = 0');
                self::$partsReady[$db] = true;
            } catch (Throwable $e) {
                self::$partsReady[$db] = false;
            }
        }
        return self::$partsReady[$db];
    }

    /**
     * v16: the date groups of a crate, in the order its kilos come out (earliest expiry first):
     * [[prod, exp, qty put in, loose group it came from], ...]. A crate with one date: its own dates, all it came in with.
     */
    public static function parts(array $c): array
    {
        $id = (int)($c['id'] ?? 0);
        $rows = [];
        if ($id && self::partsReady()) {
            $k = DB::databaseName() . ':' . $id;
            if (!array_key_exists($k, self::$partsCache)) {
                self::$partsCache[$k] = DB::all('SELECT production_date AS p, expiry_date AS e, qty AS q, from_lot AS f FROM crate_parts WHERE crate_id = :c ORDER BY seq, id', ['c' => $id]);
            }
            $rows = self::$partsCache[$k];
        }
        if (count($rows) > 1) {
            return array_map(fn($r) => [$r['p'] ?: null, $r['e'] ?: null, round((float)$r['q'], 4), $r['f']], $rows);
        }
        return [[($c['production_date'] ?? null) ?: null, ($c['expiry_date'] ?? null) ?: null, round((float)($c['qty_in'] ?? 0), 4), null]];
    }

    /** v16: reads the parts of many crates at once (lists), so parts() asks nothing more for them */
    public static function primeParts(array $crateIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $crateIds))));
        if (!$ids || !self::partsReady()) {
            return;
        }
        $db = DB::databaseName();
        foreach (array_chunk($ids, 500) as $chunk) {
            $found = [];
            [$in, $p] = DB::in('pp', $chunk);
            foreach (DB::all("SELECT crate_id, production_date AS p, expiry_date AS e, qty AS q, from_lot AS f FROM crate_parts WHERE crate_id IN $in ORDER BY crate_id, seq, id", $p) as $r) {
                $found[(int)$r['crate_id']][] = ['p' => $r['p'], 'e' => $r['e'], 'q' => $r['q'], 'f' => $r['f']];
            }
            foreach ($chunk as $id) {
                self::$partsCache[$db . ':' . $id] = $found[$id] ?? [];
            }
        }
    }

    /** v16: parts() of a crate by its id */
    public static function partsOfId(int $crateId): array
    {
        $c = DB::row('SELECT id, production_date, expiry_date, qty_in FROM crates WHERE id = :c', ['c' => $crateId]);
        return $c ? self::parts($c) : [[null, null, 0.0, null]];
    }

    /** v16: the crate holds kilos of more than one production / expiry date */
    public static function mixed(array $c): bool
    {
        return count(self::parts($c)) > 1;
    }

    /**
     * v16: the date groups of $qty taken out of a crate whose parts are $parts, after $from was taken out already:
     * [[prod, exp, qty], ...]. The kilos come out part by part (earliest expiry first); the last part takes whatever a
     * crate holds beyond what was put in it.
     */
    public static function split(array $parts, float $from, float $qty): array
    {
        $qty = round($qty, 4);
        if ($qty <= self::EPS || !$parts) {
            return [];
        }
        $from = max(0.0, round($from, 4));
        $end = $from + $qty;
        $out = [];
        $pos = 0.0;
        $n = count($parts);
        foreach (array_values($parts) as $i => $p) {
            $a = $pos;
            $b = $pos + (float)$p[2];
            $pos = $b;
            if ($i === $n - 1) {
                $b = max($b, $end);
            }
            $lo = max($a, $from);
            $hi = min($b, $end);
            if ($hi - $lo > self::EPS) {
                $out[] = [$p[0] ?: null, $p[1] ?: null, round($hi - $lo, 4)];
            }
        }
        return $out ?: [[$parts[$n - 1][0] ?: null, $parts[$n - 1][1] ?: null, $qty]];
    }

    /** v16: what is left in a crate, by date group (its qty_left, from the parts not taken out yet) */
    public static function partsLeft(array $c): array
    {
        $left = round((float)($c['qty_left'] ?? 0), 4);
        return self::split(self::parts($c), (float)($c['qty_in'] ?? 0) - $left, $left);
    }

    /** v16: each date of a crate with what was put in and what is left of it: [[prod, exp, put in, left], ...] (one row for a crate with one date) */
    public static function partsWithLeft(array $c): array
    {
        $taken = round((float)($c['qty_in'] ?? 0) - (float)($c['qty_left'] ?? 0), 4);
        $parts = self::parts($c);
        $out = [];
        $n = count($parts);
        foreach (array_values($parts) as $i => $p) {
            $q = (float)$p[2];
            $left = $i === $n - 1 ? max(0.0, round((float)($c['qty_left'] ?? 0) - array_sum(array_column($out, 3)), 4)) : round(max(0.0, min($q, $q - $taken)), 4);
            $taken = round($taken - $q, 4);
            $out[] = [$p[0] ?: null, $p[1] ?: null, round($q, 4), $left];
        }
        return $out;
    }

    /** v16: the dates of a crate as the screens show them: "Exp. 12/03/2026" or "Exp. 12/03/2026 (6.60 kg) + 12/10/2026 (6.70 kg)" */
    public static function datesText(array $c, ?string $unit = null, bool $left = true): string
    {
        $parts = $left ? self::partsLeft($c) : array_map(fn($p) => [$p[0], $p[1], $p[2]], self::parts($c));
        $unit ??= self::baseUnit((int)($c['item_id'] ?? 0));
        if (count($parts) <= 1) {
            $p = $parts[0] ?? [($c['production_date'] ?? null) ?: null, ($c['expiry_date'] ?? null) ?: null, 0];
            return $p[1] ? 'Exp. ' . fdate($p[1]) : ($p[0] ? 'Prod. ' . fdate($p[0]) : '');
        }
        return 'Exp. ' . implode(' + ', array_map(fn($p) => ($p[1] ? fdate($p[1]) : 'no date') . ' (' . self::fig($p[2], $unit) . ' ' . $unit . ')', $parts));
    }

    /**
     * v16: the Production and Expiry cells of a crate in the lists: one date each, or for a crate filled from two groups
     * each date on its own line, with the kilos of it (left in an open crate, put in otherwise)
     */
    public static function dateCells(array $c, string $expClass = '', ?string $unit = null): string
    {
        $all = self::parts($c);
        $parts = $all;
        if (count($all) > 1 && ($c['status'] ?? 'open') === 'open') {
            $parts = self::partsLeft($c) ?: $all;
        }
        if (count($parts) < 2) {
            $p = count($all) > 1 ? $parts[0] : [($c['production_date'] ?? null) ?: null, ($c['expiry_date'] ?? null) ?: null];
            return '<td>' . h(fdate($p[0])) . '</td><td class="' . h($expClass) . '">' . h(fdate($p[1])) . '</td>';
        }
        $unit ??= self::baseUnit((int)($c['item_id'] ?? 0));
        $prod = $exp = '';
        foreach ($parts as $p) {
            $prod .= '<span>' . h(fdate($p[0])) . '</span>';
            $exp .= '<span>' . h(fdate($p[1])) . ' <small>' . self::fig($p[2], $unit) . '</small></span>';
        }
        return '<td class="crate-dates">' . $prod . '</td><td class="crate-dates ' . h($expClass) . '">' . $exp . '</td>';
    }

    /** v16: Txn::save tells which document its lines' shares are worked out for (null: done) */
    public static function sharing(?int $txnId): void
    {
        self::$sharingTxn = $txnId;
        self::$sharingRun = [];
    }

    /** v16: what was taken out of a crate before the line being saved: by other documents, then by its earlier lines */
    private static function takenBefore(array $c): float
    {
        $taken = (float)$c['qty_in'] - (float)$c['qty_left'];
        if (self::$sharingTxn) {
            $taken -= (float)DB::value('SELECT COALESCE(SUM(qty),0) FROM crate_movements WHERE crate_id = :c AND txn_id = :t AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')',
                ['c' => $c['id'], 't' => self::$sharingTxn]);
        }
        return max(0.0, round($taken + (self::$sharingRun[(int)$c['id']] ?? 0.0), 4));
    }

    /**
     * v15: the crates a document moved away from a site, as they were when they left: qty_left is what each held then
     * (what was sold from it at the other site since is added back) and site_id is the site they left. Crates the
     * document filled itself from loose stock are not among them (they did not exist before it).
     */
    public static function movedBy(int $txnId, int $siteId, ?int $itemId = null): array
    {
        $rows = DB::all("SELECT c.*, v.name AS vendor_name, m.id AS move_id, m.line_id AS move_line_id, m.site2_id AS moved_to
                           FROM crate_movements m JOIN crates c ON c.id = m.crate_id LEFT JOIN vendors v ON v.id = c.vendor_id
                          WHERE m.txn_id = :t AND m.kind = 'transfer' AND m.site_id = :s AND (c.receive_txn_id IS NULL OR c.receive_txn_id <> :t2)"
            . ($itemId ? ' AND c.item_id = :i' : '') . ' ORDER BY m.id',
            ['t' => $txnId, 's' => $siteId, 't2' => $txnId] + ($itemId ? ['i' => $itemId] : []));
        foreach ($rows as &$r) {
            $since = (float)DB::value('SELECT COALESCE(SUM(qty),0) FROM crate_movements WHERE crate_id = :c AND id > :m AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')',
                ['c' => $r['id'], 'm' => $r['move_id']]);
            $r['qty_left'] = round((float)$r['qty_left'] + $since, 4);
            $r['site_id'] = $siteId;
            $r['moved_by_txn'] = 1;
        }
        unset($r);
        return $rows;
    }

    /** crate id => base units the transaction took out of it */
    public static function takenBy(int $txnId): array
    {
        $out = [];
        foreach (DB::all('SELECT crate_id, SUM(qty) AS q FROM crate_movements WHERE txn_id = :t AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ') GROUP BY crate_id', ['t' => $txnId]) as $r) {
            $out[(int)$r['crate_id']] = (float)$r['q'];
        }
        return $out;
    }

    /** Base units of an item at a site still in open crates */
    public static function inCrates(int $itemId, int $siteId): float
    {
        return round((float)DB::value("SELECT COALESCE(SUM(qty_left),0) FROM crates WHERE item_id = :i AND site_id = :s AND status = 'open'", ['i' => $itemId, 's' => $siteId]), 4);
    }

    /** Loose stock: what is on hand at the site and not in an open crate */
    public static function loose(int $itemId, int $siteId): float
    {
        return round(Stock::bookQty($itemId, $siteId) - self::inCrates($itemId, $siteId), 4);
    }

    /**
     * v3: loose stock as a document sees it: with $txnId, what that document did to the stock and to the crates is
     * counted back in (it is being edited, and may already be off the books).
     */
    public static function looseFor(int $itemId, int $siteId, ?int $txnId): float
    {
        if (!$txnId) {
            return self::loose($itemId, $siteId);
        }
        $own = -(float)DB::value('SELECT COALESCE(SUM(qty),0) FROM inventory_movements WHERE txn_id = :t AND item_id = :i AND site_id = :s', ['t' => $txnId, 'i' => $itemId, 's' => $siteId]);
        $ownCrates = (float)DB::value('SELECT COALESCE(SUM(m.qty),0) FROM crate_movements m JOIN crates c ON c.id = m.crate_id
                                        WHERE m.txn_id = :t AND m.kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ') AND c.item_id = :i AND c.site_id = :s',
            ['t' => $txnId, 'i' => $itemId, 's' => $siteId]);
        // v15: the crates it sent away whole come back as crates, not as loose stock
        $moved = array_sum(array_map(fn($r) => (float)$r['qty_left'], self::movedBy($txnId, $siteId, $itemId)));
        return round(Stock::bookQty($itemId, $siteId) + $own - (self::inCrates($itemId, $siteId) + $ownCrates + $moved), 4);
    }

    /** v3: the open crates of each crate item, by site: item id => [site id => number of open crates] */
    public static function openCounts(): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (DB::all("SELECT item_id, site_id, COUNT(*) AS n FROM crates WHERE status = 'open' GROUP BY item_id, site_id") as $r) {
            $out[(int)$r['item_id']][(int)$r['site_id']] = (int)$r['n'];
        }
        return $out;
    }

    /**
     * v3: the crates of a line of Adjust Quantity/Value on Hand ($row['crates'], JSON from the crate window): each crate's
     * difference, [{id, qty (+ added, - taken out), no}], and the loose stock's difference, {id: 'loose', qty}.
     * A crate can go down to 0, or up to what it came in with; loose stock can go down only as far as there is.
     * Returns null when the line names no crate, else ['dir' => 'adjust', 'rows', 'qty' (crates), 'loose', 'total',
     * 'count'] with the rows carrying the crates' dates.
     */
    public static function adjustRows(array $row, int $itemId, string $label, int $siteId, ?int $txnId): ?array
    {
        $raw = $row['crates'] ?? '';
        $list = is_array($raw) ? $raw : (trim((string)$raw) !== '' ? json_decode((string)$raw, true) : null);
        if (!is_array($list) || !$list) {
            return null;
        }
        if (!self::crateUnit($itemId)) {
            fail($label . ' is not kept in crates: its U/M set has no crate unit.');
        }
        $base = self::baseUnit($itemId);
        $avail = [];
        foreach (self::open($itemId, $siteId, $txnId) as $c) {
            $avail[(int)$c['id']] = $c;
        }
        $rows = [];
        $total = 0.0;
        $loose = 0.0;
        $seen = [];
        foreach ($list as $c) {
            $d = round(to_num($c['qty'] ?? 0), 4);
            if (($c['id'] ?? '') === 'loose') {
                $loose = $d;
                continue;
            }
            $id = (int)($c['id'] ?? 0);
            if (!$id || abs($d) <= self::EPS) {
                continue;
            }
            if (isset($seen[$id])) {
                fail('A crate is adjusted twice on ' . $label . '.');
            }
            $seen[$id] = 1;
            $crate = $avail[$id] ?? null;
            if (!$crate) {
                $no = DB::value('SELECT crate_no FROM crates WHERE id = :id', ['id' => $id]);
                fail(self::word($itemId) . ' ' . ($no ?: '#' . $id) . ' of ' . $label . ' is no longer open at this site. Open the ' . strtolower(self::word($itemId, true)) . ' of the line again.');
            }
            $left = (float)$crate['qty_left'];
            if ($left + $d < -self::EPS) {
                fail(self::word($itemId) . ' ' . $crate['crate_no'] . ' of ' . $label . ' has ' . self::fig($left, $base) . ' ' . $base . '; it cannot go down by ' . self::fig(-$d, $base) . '.');
            }
            if ($left + $d > (float)$crate['qty_in'] + self::EPS) {
                fail(self::word($itemId) . ' ' . $crate['crate_no'] . ' of ' . $label . ' came in with ' . self::fig($crate['qty_in'], $base) . ' ' . $base . '; an adjustment can put it back up to that, not above it.');
            }
            $rows[] = ['id' => $id, 'qty' => $d, 'no' => $crate['crate_no'], 'left' => $left, 'prod' => $crate['production_date'], 'exp' => $crate['expiry_date']];
            $total += $d;
        }
        if ($loose < -self::EPS) {
            $have = max(0.0, self::looseFor($itemId, $siteId, $txnId));
            if (-$loose > $have + self::EPS) {
                fail($label . ' has ' . self::fig($have, $base) . ' ' . $base . ' of loose stock here (not in a crate); the loose stock cannot go down by ' . self::fig(-$loose, $base) . '. Lower the crates themselves instead.');
            }
        }
        if (!$rows && abs($loose) <= self::EPS) {
            return null;
        }
        return ['dir' => 'adjust', 'rows' => $rows, 'qty' => round($total, 4), 'loose' => round($loose, 4), 'total' => round($total + $loose, 4), 'count' => count($rows)];
    }

    /** The open crates of several items at a site, for the POS and the line grids: item id => [crate, ...] */
    public static function openForItems(array $itemIds, int $siteId, ?int $txnId = null): array
    {
        $out = [];
        foreach (array_keys(self::crateItems($itemIds)) as $iid) {
            $list = [];
            foreach (self::open($iid, $siteId, $txnId) as $c) {
                $list[] = self::js($c);
            }
            $out[$iid] = $list;
        }
        return $out;
    }

    /** A crate as the screens' scripts use it */
    public static function js(array $c): array
    {
        // v16: a crate with two dates: the dates of what is left in it, the earliest first
        $left = self::mixed($c) ? self::partsLeft($c) : [];
        $prod = $left ? ($left[0][0] ?: '') : ($c['production_date'] ?: '');
        $exp = $left ? ($left[0][1] ?: '') : ($c['expiry_date'] ?: '');
        return [
            'id' => (int)$c['id'], 'no' => (string)$c['crate_no'], 'pcs' => (float)$c['pcs'], 'qty' => round((float)$c['qty_left'], 4),
            'qin' => round((float)$c['qty_in'], 4), 'prod' => $prod, 'exp' => $exp,
            'recv' => $c['received_date'], 'vendor' => $c['vendor_name'] ?? '',
            'days' => $exp ? (int)floor((strtotime($exp) - strtotime(today())) / 86400) : null,
        ] + (count($left) > 1 ? ['parts' => array_map(fn($p) => ['prod' => $p[0] ?: '', 'exp' => $p[1] ?: '', 'qty' => round((float)$p[2], 4)], $left)] : []);
    }

    // ------------------------------------------------------------------ reading a line posted from a form

    /**
     * The crates of a posted line ($row['crates'], JSON from the crate window) for parse_item_lines().
     *   $dir 'in'  : rows [{id?, no, pcs, qty, prod, exp}] typed for stock coming in
     *   $dir 'out' : rows [{id, qty}] chosen from the open crates for stock going out
     * Returns null when the line carries no crates, else ['dir', 'rows', 'qty' (total), 'count', 'prod', 'exp'].
     * $wholeOnly: the line is in crates, so a crate goes whole.
     */
    public static function fromRow(array $row, int $itemId, string $dir, bool $wholeOnly, string $label, int $siteId, ?int $txnId, ?string $txnDate): ?array
    {
        $raw = $row['crates'] ?? '';
        $list = is_array($raw) ? $raw : (trim((string)$raw) !== '' ? json_decode((string)$raw, true) : null);
        if (!is_array($list) || !$list) {
            return null;
        }
        if (!self::crateUnit($itemId)) {
            fail($label . ' is not kept in crates: its U/M set has no crate unit.');
        }
        $rows = [];
        $total = 0.0;
        if ($dir === 'in') {
            $seen = [];
            foreach (array_values($list) as $i => $c) {
                $q = round(to_num($c['qty'] ?? 0), 4);
                $no = trim((string)($c['no'] ?? ''));
                if ($q <= 0 && $no === '') {
                    continue;
                }
                if ($q <= 0) {
                    fail('Enter the ' . self::baseUnit($itemId) . ' of ' . strtolower(self::word($itemId)) . ' ' . ($no !== '' ? $no : '#' . ($i + 1)) . ' of ' . $label . '.');
                }
                if ($no !== '' && isset($seen[mb_strtolower($no)])) {
                    fail(self::word($itemId) . ' number ' . $no . ' is typed twice on ' . $label . '.');
                }
                $seen[mb_strtolower($no)] = 1;
                $prod = Lots::date($c['prod'] ?? '', 'production date');
                $exp = Lots::date($c['exp'] ?? '', 'expiry date');
                Lots::check($prod, $exp, $label . ' crate ' . ($no !== '' ? $no : '#' . ($i + 1)), false, $txnDate);
                $rows[] = [
                    'id' => !empty($c['id']) ? (int)$c['id'] : null, 'no' => $no, 'pcs' => max(0.0, round(to_num($c['pcs'] ?? 0), 2)),
                    'qty' => $q, 'prod' => $prod, 'exp' => $exp,
                ];
                $total += $q;
            }
        } else {
            $avail = [];
            foreach (self::open($itemId, $siteId, $txnId) as $c) {
                $avail[(int)$c['id']] = $c;
            }
            $seen = [];
            foreach ($list as $c) {
                $id = (int)($c['id'] ?? 0);
                if (!$id) {
                    continue;
                }
                if (isset($seen[$id])) {
                    fail('A crate is chosen twice on ' . $label . '.');
                }
                $seen[$id] = 1;
                $crate = $avail[$id] ?? null;
                if (!$crate) {
                    $no = DB::value('SELECT crate_no FROM crates WHERE id = :id', ['id' => $id]);
                    fail(self::word($itemId) . ' ' . ($no ?: '#' . $id) . ' of ' . $label . ' is no longer open at this site. Choose the ' . strtolower(self::word($itemId, true)) . ' again.');
                }
                $left = (float)$crate['qty_left'];
                $q = $wholeOnly ? $left : round(to_num($c['qty'] ?? $left), 4);
                if ($q <= 0) {
                    continue;
                }
                if ($q > $left + self::EPS) {
                    fail(self::word($itemId) . ' ' . $crate['crate_no'] . ' of ' . $label . ' has only ' . qty($left) . ' ' . self::baseUnit($itemId) . ' left; ' . qty($q) . ' cannot be taken from it.');
                }
                $rows[] = ['id' => $id, 'qty' => min($q, $left), 'whole' => abs($q - $left) <= self::EPS ? 1 : 0, 'no' => $crate['crate_no'],
                    'prod' => $crate['production_date'], 'exp' => $crate['expiry_date']];
                $total += min($q, $left);
            }
        }
        if (!$rows) {
            return null;
        }
        // the dates of the line: the crates' own dates when they all share them, else the oldest of them
        $prods = array_values(array_unique(array_filter(array_column($rows, 'prod'))));
        $exps = array_values(array_unique(array_filter(array_column($rows, 'exp'))));
        sort($prods);
        sort($exps);
        return ['dir' => $dir, 'rows' => $rows, 'qty' => round($total, 4), 'count' => count($rows), 'prod' => $prods[0] ?? null, 'exp' => $exps[0] ?? null];
    }

    /**
     * Kilos sold without a crate may only come from loose stock: stock received in crates is sold by the crate,
     * unless the crates are converted to kilos first. Checked once for all the lines of a sale.
     */
    public static function checkLoose(array $lines, ?int $siteId, ?int $txnId, string $doing = 'sale'): void
    {
        if (!self::ready()) {
            return;
        }
        $need = [];
        foreach ($lines as $l) {
            // the items of an item group are taken from the oldest crates automatically, as their dates are (first in, first out)
            if (empty($l['item_id']) || isset($l['_crates']['rows']) || !empty($l['group_ref'])) {
                continue;
            }
            $sid = (int)($l['site_id'] ?? 0) ?: (int)$siteId;
            if (!$sid || (float)$l['qty'] <= 0 || !self::crateUnit((int)$l['item_id'])) {
                continue;
            }
            $need[(int)$l['item_id'] . ':' . $sid] = ($need[(int)$l['item_id'] . ':' . $sid] ?? 0.0) + (float)$l['qty'];
        }
        foreach ($need as $key => $q) {
            [$iid, $sid] = array_map('intval', explode(':', $key));
            if (!DB::value("SELECT 1 FROM crates WHERE item_id = :i AND site_id = :s AND status = 'open' LIMIT 1", ['i' => $iid, 's' => $sid])
                && !($txnId && DB::value('SELECT 1 FROM crate_movements m JOIN crates c ON c.id = m.crate_id WHERE m.txn_id = :t AND c.item_id = :i LIMIT 1', ['t' => $txnId, 'i' => $iid]))) {
                continue;   // nothing of it is in crates here: kilos are sold as they always were
            }
            // what this document already took counts back in (it is being edited; v15: crates it sent away whole stay crates)
            $loose = self::looseFor($iid, $sid, $txnId);
            if ($q > max(0.0, $loose) + self::EPS) {
                $it = DB::row('SELECT code, name FROM items WHERE id = :i', ['i' => $iid]);
                $site = (string)DB::value('SELECT name FROM sites WHERE id = :s', ['s' => $sid]);
                $unit = self::baseUnit($iid);
                if ($doing === 'adjustment') {
                    fail($it['code'] . ' ' . $it['name'] . ' is kept in crates at ' . $site . ': ' . qty(max(0.0, $loose)) . ' ' . $unit . ' of it is loose, and this adjustment lowers it by '
                        . qty($q) . ' ' . $unit . ' without naming a crate. Press Crates on the line and type the new weight of each crate adjusted, '
                        . 'so every crate keeps its own weight.');
                }
                if ($doing === 'dispatch') {
                    fail($it['code'] . ' ' . $it['name'] . ' is kept in crates at ' . $site . ': ' . qty(max(0.0, $loose)) . ' ' . $unit . ' of it is loose, and this dispatch takes '
                        . qty($q) . ' ' . $unit . ' of loose stock. Press Crates on the line to send the crates themselves, or dispatch less of the loose stock.');
                }
                if ($doing === 'transfer') {
                    fail($it['code'] . ' ' . $it['name'] . ' is kept in crates at ' . $site . ': ' . qty(max(0.0, $loose)) . ' ' . $unit . ' of it is loose, and this transfer moves '
                        . qty($q) . ' ' . $unit . ' without naming a crate. Press Crates on the line to move the crates themselves (they keep their numbers and dates), '
                        . 'or convert crates to loose stock first (Inventory > Convert Crates to Kilos).');
                }
                fail($it['code'] . ' ' . $it['name'] . ' is kept in crates at ' . $site . ': ' . qty(max(0.0, $loose)) . ' ' . $unit . ' of it is loose, and this sale takes '
                    . qty($q) . ' ' . $unit . ' without naming a crate. Press Crates on the line to choose the crate it comes from, sell it by the crate, '
                    . 'or convert crates to loose stock first (Inventory > Convert Crates to Kilos).');
            }
        }
    }

    // ------------------------------------------------------------------ after a transaction is saved

    /**
     * Called by Txn::save once the lines are written and posted. $map: line id => the crates of the line as read by
     * fromRow() (null: the line has no crates any more). Lines not in $map keep the crates they already had.
     */
    public static function afterSave(int $txnId, array $map): void
    {
        if (!self::ready()) {
            return;
        }
        $t = DB::row('SELECT * FROM transactions WHERE id = :id', ['id' => $txnId]);
        if (!$t) {
            return;
        }
        $lines = [];
        foreach (DB::all('SELECT * FROM transaction_lines WHERE txn_id = :t', ['t' => $txnId]) as $l) {
            $lines[(int)$l['id']] = $l;
        }
        $touched = [];      // crate ids to work out again
        $pairs = [];        // "item:site" to check against the stock on hand

        // what this transaction took automatically is worked out again from scratch
        foreach (DB::all("SELECT m.crate_id, c.item_id, c.site_id FROM crate_movements m JOIN crates c ON c.id = m.crate_id WHERE m.txn_id = :t AND m.kind = 'auto'", ['t' => $txnId]) as $r) {
            $touched[(int)$r['crate_id']] = 1;
            $pairs[$r['item_id'] . ':' . $r['site_id']] = 1;
        }
        DB::run("DELETE FROM crate_movements WHERE txn_id = :t AND kind = 'auto'", ['t' => $txnId]);

        // lines taken off the document: their crates go back (sold) or away (received)
        foreach (DB::all('SELECT id, crate_id, line_id FROM crate_movements WHERE txn_id = :t AND kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ')', ['t' => $txnId]) as $m) {
            if (!isset($lines[(int)$m['line_id']])) {
                self::undoMovement($m, $touched, $pairs);
            }
        }
        foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t', ['t' => $txnId]) as $c) {
            if (!isset($lines[(int)$c['receive_line_id']])) {
                self::removeReceived($c, $pairs);
            }
        }

        // a pending invoice or a suspended POS sale keeps its crates aside for itself until it is completed or cancelled
        $voided = (int)$t['is_voided'] === 1;
        $to = (int)($t['site2_id'] ?? 0);
        // v15: first every line lets go of the crates it no longer has, then every line takes its crates. A crate kept on
        // its line just as it was (the same crate, the same weight, the same sites) keeps its movement: a document is
        // edited without undoing what happened to its crates since (a crate sent to a van and sold there stays sold).
        $kept = [];         // line id => [row index => true] rows already in place
        $keptCount = [];    // line id => crates kept
        foreach ($map as $lineId => $data) {
            $line = $lines[(int)$lineId] ?? null;
            if (!$line) {
                continue;
            }
            $site = (int)($line['site_id'] ?: $t['site_id']);
            $dir = $data['dir'] ?? null;
            $rows = array_values((array)($data['rows'] ?? []));
            $kept[(int)$lineId] = [];
            $keptCount[(int)$lineId] = 0;
            $claim = function (callable $match) use (&$kept, $lineId, $rows): ?int {
                foreach ($rows as $i => $r) {
                    if (empty($kept[(int)$lineId][$i]) && $match($r)) {
                        $kept[(int)$lineId][$i] = true;
                        return $i;
                    }
                }
                return null;
            };
            // the line's previous crates
            foreach (DB::all('SELECT * FROM crate_movements WHERE txn_id = :t AND line_id = :l AND kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ') ORDER BY id', ['t' => $txnId, 'l' => $lineId]) as $m) {
                $keep = null;
                if (!$voided && $dir === 'out' && $m['kind'] === self::outKind((string)$t['txn_type']) && (int)$m['site_id'] === $site) {
                    $keep = $claim(fn($r) => (int)($r['id'] ?? 0) === (int)$m['crate_id'] && abs(round((float)($r['qty'] ?? 0), 4) - (float)$m['qty']) <= self::EPS);
                    if ($keep !== null) {
                        $r = $rows[$keep];
                        DB::update('crate_movements', ['move_date' => $t['txn_date'], 'whole' => (int)($r['whole'] ?? 0), 'customer_id' => $t['customer_id'],
                            'note' => isset($r['note']) && $r['note'] !== '' ? mb_substr((string)$r['note'], 0, 255) : $m['note']], 'id = :id', ['id' => $m['id']]);
                    }
                } elseif (!$voided && $dir === 'move' && $m['kind'] === 'transfer' && (int)$m['site_id'] === $site && (int)$m['site2_id'] === $to) {
                    $keep = $claim(fn($r) => (int)($r['id'] ?? 0) === (int)$m['crate_id']);
                    if ($keep !== null) {
                        DB::update('crate_movements', ['move_date' => $t['txn_date']], 'id = :id', ['id' => $m['id']]);
                    }
                } elseif (!$voided && $dir === 'pack' && $m['kind'] === 'transfer' && (int)$m['site_id'] === $site && (int)$m['site2_id'] === $to
                    && ($c = DB::row('SELECT * FROM crates WHERE id = :c AND receive_txn_id = :t AND receive_line_id = :l', ['c' => $m['crate_id'], 't' => $txnId, 'l' => $lineId]))) {
                    // a crate filled by this line, sent with it: kept when it is typed again just as it was filled
                    $keep = $claim(fn($r) => self::samePacked($c, $r));
                    if ($keep !== null) {
                        DB::update('crate_movements', ['move_date' => $t['txn_date']], 'id = :id', ['id' => $m['id']]);
                    }
                }
                if ($keep !== null) {
                    $touched[(int)$m['crate_id']] = 1;
                    $keptCount[(int)$lineId]++;
                    continue;
                }
                self::undoMovement($m, $touched, $pairs);
            }
            if ($dir !== 'in') {
                foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t AND receive_line_id = :l', ['t' => $txnId, 'l' => $lineId]) as $c) {
                    // v15: a crate filled by this line and kept where it was filled (a dispatch to the same site) is kept too
                    if (!$voided && $dir === 'pack' && (!$to || $to === $site) && (int)$c['site_id'] === $site && !DB::value("SELECT 1 FROM crate_movements WHERE crate_id = :c AND kind = 'transfer' AND txn_id = :t LIMIT 1", ['c' => $c['id'], 't' => $txnId])
                        && ($i = $claim(fn($r) => self::samePacked($c, $r))) !== null) {
                        $keptCount[(int)$lineId]++;
                        $touched[(int)$c['id']] = 1;
                        continue;
                    }
                    // kept with its transfer above: its date follows the document
                    $isKept = false;
                    foreach ($kept[(int)$lineId] as $i => $_) {
                        if ($dir === 'pack' && self::samePacked($c, $rows[$i]) && DB::value("SELECT 1 FROM crate_movements WHERE crate_id = :c AND kind = 'transfer' AND txn_id = :t LIMIT 1", ['c' => $c['id'], 't' => $txnId])) {
                            $isKept = true;
                        }
                    }
                    if ($isKept) {
                        DB::update('crates', ['received_date' => $t['txn_date']], 'id = :id', ['id' => $c['id']]);
                        DB::run("UPDATE crate_movements SET move_date = :d WHERE crate_id = :c AND kind = 'pack'", ['d' => $t['txn_date'], 'c' => $c['id']]);
                        continue;
                    }
                    self::removeReceived($c, $pairs);
                }
            }
        }
        foreach ($map as $lineId => $data) {
            $line = $lines[(int)$lineId] ?? null;
            if (!$line) {
                continue;
            }
            $site = (int)($line['site_id'] ?: $t['site_id']);
            $dir = $data['dir'] ?? null;
            $count = $keptCount[(int)$lineId] ?? 0;
            // the rows still to take (the others are already in place)
            $todo = [];
            foreach (array_values((array)($data['rows'] ?? [])) as $i => $r) {
                if (empty($kept[(int)$lineId][$i])) {
                    $todo[] = $r;
                }
            }
            if ($dir === 'in' && !$voided) {
                $count = self::syncReceived($t, $line, $site, $data['rows'], $touched, $pairs);
            } elseif ($dir === 'in') {
                foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t AND receive_line_id = :l', ['t' => $txnId, 'l' => $lineId]) as $c) {
                    self::removeReceived($c, $pairs);
                }
            } elseif ($dir === 'out' && !$voided) {
                foreach ($todo as $r) {
                    $crate = DB::row('SELECT * FROM crates WHERE id = :id', ['id' => $r['id']]);
                    if (!$crate || (int)$crate['item_id'] !== (int)$line['item_id'] || (int)$crate['site_id'] !== $site || $crate['status'] === 'converted') {
                        fail(self::word((int)$line['item_id']) . ' ' . ($crate['crate_no'] ?? '#' . $r['id']) . ' is not an open ' . strtolower(self::word((int)$line['item_id'])) . ' of this item at this site.');
                    }
                    DB::insert('crate_movements', [
                        'crate_id' => (int)$r['id'], 'move_date' => $t['txn_date'], 'kind' => self::outKind((string)$t['txn_type']), 'txn_id' => $txnId, 'line_id' => (int)$lineId,
                        'qty' => round((float)$r['qty'], 4), 'whole' => (int)($r['whole'] ?? 0), 'site_id' => $site, 'customer_id' => $t['customer_id'],
                        'note' => isset($r['note']) && $r['note'] !== '' ? mb_substr((string)$r['note'], 0, 255) : null,
                        'created_by' => Auth::id(),
                    ]);
                    $touched[(int)$r['id']] = 1;
                    $count++;
                }
                $pairs[$line['item_id'] . ':' . $site] = 1;
            } elseif ($dir === 'adjust' && !$voided) {
                // v3: each crate's own adjustment (qty kept as what was taken out of it: negative when kilos were put back)
                foreach ($todo as $r) {
                    $crate = DB::row('SELECT * FROM crates WHERE id = :id', ['id' => $r['id']]);
                    if (!$crate || (int)$crate['item_id'] !== (int)$line['item_id'] || (int)$crate['site_id'] !== $site || $crate['status'] === 'converted') {
                        fail(self::word((int)$line['item_id']) . ' ' . ($crate['crate_no'] ?? '#' . $r['id']) . ' is not an open ' . strtolower(self::word((int)$line['item_id'])) . ' of this item at this site.');
                    }
                    $d = round((float)$r['qty'], 4);
                    DB::insert('crate_movements', [
                        'crate_id' => (int)$r['id'], 'move_date' => $t['txn_date'], 'kind' => 'adjust', 'txn_id' => $txnId, 'line_id' => (int)$lineId,
                        'qty' => -$d, 'whole' => isset($r['left']) && $d < 0 && abs((float)$r['left'] + $d) <= self::EPS ? 1 : 0, 'site_id' => $site,
                        'note' => mb_substr(trim((string)$line['description']) !== '' ? trim((string)$line['description']) : 'Adjusted', 0, 255),
                        'created_by' => Auth::id(),
                    ]);
                    $touched[(int)$r['id']] = 1;
                    $count++;
                }
                $pairs[$line['item_id'] . ':' . $site] = 1;
            } elseif ($dir === 'pack' && !$voided) {
                // v4: loose kilos (or packs) of the site put into new crates, which then go with the dispatch to the other site
                $unitCost = (float)$line['qty'] > 0 && (float)$line['cost_amount'] > 0 ? round((float)$line['cost_amount'] / (float)$line['qty'], 4)
                    : TransferClosing::unitCost((int)$line['item_id']);
                foreach ($todo as $r) {
                    $cid = self::makePacked((int)$line['item_id'], $site, $r, $unitCost, (string)$t['txn_date'], $txnId, (int)$lineId, 'Packed from loose stock');
                    if ($to && $to !== $site) {
                        DB::insert('crate_movements', [
                            'crate_id' => $cid, 'move_date' => $t['txn_date'], 'kind' => 'transfer', 'txn_id' => $txnId, 'line_id' => (int)$lineId,
                            'qty' => 0, 'site_id' => $site, 'site2_id' => $to, 'created_by' => Auth::id(),
                        ]);
                        DB::update('crates', ['site_id' => $to], 'id = :id', ['id' => $cid]);
                    }
                    $touched[$cid] = 1;
                    $count++;
                }
                $pairs[$line['item_id'] . ':' . $site] = 1;
                if ($to) {
                    $pairs[$line['item_id'] . ':' . $to] = 1;
                }
            } elseif ($dir === 'move' && !$voided) {
                foreach ($todo as $r) {
                    $crate = DB::row('SELECT * FROM crates WHERE id = :id', ['id' => $r['id']]);
                    if (!$crate || $crate['status'] !== 'open' || (int)$crate['item_id'] !== (int)$line['item_id'] || (int)$crate['site_id'] !== $site) {
                        fail(self::word((int)$line['item_id']) . ' ' . ($crate['crate_no'] ?? '#' . $r['id']) . ' is not an open ' . strtolower(self::word((int)$line['item_id'])) . ' of this item at the site it is moved from.');
                    }
                    DB::insert('crate_movements', [
                        'crate_id' => (int)$r['id'], 'move_date' => $t['txn_date'], 'kind' => 'transfer', 'txn_id' => $txnId, 'line_id' => (int)$lineId,
                        'qty' => 0, 'site_id' => $site, 'site2_id' => $to, 'created_by' => Auth::id(),
                    ]);
                    DB::update('crates', ['site_id' => $to], 'id = :id', ['id' => (int)$r['id']]);
                    $touched[(int)$r['id']] = 1;
                    $count++;
                }
                $pairs[$line['item_id'] . ':' . $site] = 1;
                $pairs[$line['item_id'] . ':' . $to] = 1;
            }
            DB::run('UPDATE transaction_lines SET crate_count = :n WHERE id = :id', ['n' => $count, 'id' => $lineId]);
        }

        // a sale that was voided, suspended or left pending holds no crate
        if ($voided) {
            foreach (DB::all('SELECT id, crate_id, line_id FROM crate_movements WHERE txn_id = :t AND kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ')', ['t' => $txnId]) as $m) {
                self::undoMovement($m, $touched, $pairs);
            }
        }

        // every item and site the transaction moved stock for
        foreach (DB::all('SELECT DISTINCT item_id, site_id FROM inventory_movements WHERE txn_id = :t', ['t' => $txnId]) as $r) {
            $pairs[$r['item_id'] . ':' . $r['site_id']] = 1;
        }
        foreach (array_keys($touched) as $cid) {
            self::recompute((int)$cid);
            // the same crate chosen on two lines of the document can not give more than it holds
            $over = DB::row('SELECT c.crate_no, c.qty_in, SUM(m.qty) AS q FROM crates c JOIN crate_movements m ON m.crate_id = c.id AND m.kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')
                              WHERE c.id = :c GROUP BY c.id, c.crate_no, c.qty_in', ['c' => $cid]);
            if ($over && (float)$over['q'] > (float)$over['qty_in'] + self::EPS) {
                fail(self::wordOfCrate((int)$cid) . ' ' . $over['crate_no'] . ' holds ' . qty($over['qty_in']) . ' in all; more than that is being taken from it. Check the ' . strtolower(self::wordOfCrate((int)$cid)) . 's chosen on each line.');
            }
            if ($over && (float)$over['q'] < -self::EPS) {
                fail(self::wordOfCrate((int)$cid) . ' ' . $over['crate_no'] . ' came in with ' . qty($over['qty_in']) . '; an adjustment cannot put more than that back in it.');
            }
        }
        foreach (array_keys($pairs) as $key) {
            [$iid, $sid] = array_map('intval', explode(':', (string)$key));
            if ($iid && $sid) {
                self::reconcile($iid, $sid, $txnId, (string)$t['txn_date']);
            }
        }
    }

    /**
     * A transaction is voided (stays on file) or deleted: crates it sold go back, crates it received go away
     * (refused when another document already sold from them).
     */
    public static function release(int $txnId, bool $deleting): void
    {
        if (!self::ready()) {
            return;
        }
        $touched = [];
        $pairs = [];
        foreach (DB::all('SELECT id, crate_id, line_id FROM crate_movements WHERE txn_id = :t AND kind IN (' . self::sqlKinds(array_merge(self::CHOSEN_KINDS, ['auto'])) . ')', ['t' => $txnId]) as $m) {
            self::undoMovement($m, $touched, $pairs);
        }
        foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t', ['t' => $txnId]) as $c) {
            self::removeReceived($c, $pairs);
        }
        DB::run('DELETE FROM crate_movements WHERE txn_id = :t', ['t' => $txnId]);
        if (!$deleting) {
            DB::run('UPDATE transaction_lines SET crate_count = 0 WHERE txn_id = :t', ['t' => $txnId]);
        }
        foreach (array_keys($touched) as $cid) {
            self::recompute((int)$cid);
        }
        $date = (string)(DB::value('SELECT txn_date FROM transactions WHERE id = :t', ['t' => $txnId]) ?: today());
        foreach (array_keys($pairs) as $key) {
            [$iid, $sid] = array_map('intval', explode(':', (string)$key));
            if ($iid && $sid) {
                self::reconcile($iid, $sid, $deleting ? null : $txnId, $date);
            }
        }
    }

    /**
     * v15: the movements of one crate on a document are put back (a move brings the crate back where it was, a sale or
     * a shrinkage gives the kilos back), without the crates being squared with the stock: the caller saves the document
     * again straight after (Inventory Transfer Closing, edited). Refused when the crate has moved on since.
     */
    public static function detachCrate(int $txnId, int $crateId): void
    {
        $touched = [];
        $pairs = [];
        foreach (DB::all('SELECT id, crate_id, line_id FROM crate_movements WHERE txn_id = :t AND crate_id = :c AND kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ') ORDER BY id DESC',
            ['t' => $txnId, 'c' => $crateId]) as $m) {
            self::undoMovement($m, $touched, $pairs);
        }
        foreach (array_keys($touched) as $cid) {
            self::recompute((int)$cid);
        }
    }

    /** Puts back what one movement did (a sale gives the kilos back; a move puts the crate back where it was) */
    private static function undoMovement(array $m, array &$touched, array &$pairs): void
    {
        $mv = DB::row('SELECT m.*, c.item_id, c.site_id AS crate_site FROM crate_movements m JOIN crates c ON c.id = m.crate_id WHERE m.id = :id', ['id' => $m['id']]);
        if (!$mv) {
            return;
        }
        if ($mv['kind'] === 'transfer') {
            // the crate goes back to the site it came from, unless it has moved on since
            $later = DB::row('SELECT txn_id, kind FROM crate_movements WHERE crate_id = :c AND id > :id AND kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ') AND (txn_id IS NULL OR txn_id <> :t) ORDER BY id LIMIT 1',
                ['c' => $mv['crate_id'], 'id' => $mv['id'], 't' => (int)$mv['txn_id']]);
            if ($later) {
                // v15: says where it went and what used it since
                $w = self::word((int)$mv['item_id']);
                $no = (string)DB::value('SELECT crate_no FROM crates WHERE id = :c', ['c' => $mv['crate_id']]);
                $at = (string)DB::value('SELECT name FROM sites WHERE id = :s', ['s' => (int)$mv['site2_id']]);
                $doc = $later['txn_id'] && ($lt = Txn::load((int)$later['txn_id'])) ? Txn::ref($lt) : 'another document';
                fail($w . ' ' . $no . ' went to ' . ($at !== '' ? $at : 'the other site') . ' and was ' . (['transfer' => 'moved again', 'shrink' => 'adjusted for shrinkage', 'shortage' => 'charged as a shortage', 'adjust' => 'adjusted'][$later['kind']] ?? 'sold from')
                    . ' on ' . $doc . ' since, so it cannot be taken back. Keep ' . strtolower($w) . ' ' . $no . ' as it was, or change ' . $doc . ' first.');
            }
            DB::update('crates', ['site_id' => (int)$mv['site_id']], 'id = :id', ['id' => (int)$mv['crate_id']]);
            $pairs[$mv['item_id'] . ':' . $mv['site_id']] = 1;
            $pairs[$mv['item_id'] . ':' . $mv['site2_id']] = 1;
        } else {
            $pairs[$mv['item_id'] . ':' . $mv['crate_site']] = 1;
        }
        DB::run('DELETE FROM crate_movements WHERE id = :id', ['id' => $mv['id']]);
        $touched[(int)$mv['crate_id']] = 1;
    }

    /** Crates typed on a receiving line: kept ones are updated, new ones added, the others removed */
    private static function syncReceived(array $t, array $line, int $site, array $rows, array &$touched, array &$pairs): int
    {
        $existing = [];
        foreach (DB::all('SELECT * FROM crates WHERE receive_txn_id = :t AND receive_line_id = :l', ['t' => $t['id'], 'l' => $line['id']]) as $c) {
            $existing[(int)$c['id']] = $c;
        }
        $keep = [];
        $n = 0;
        foreach ($rows as $r) {
            $no = $r['no'] !== '' ? $r['no'] : null;
            $id = $r['id'] && isset($existing[$r['id']]) ? (int)$r['id'] : null;
            if ($id) {
                $c = $existing[$id];
                $out = round((float)DB::value('SELECT COALESCE(SUM(qty),0) FROM crate_movements WHERE crate_id = :c AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')', ['c' => $id]), 4);
                if ($out > 0 && (float)$r['qty'] + self::EPS < $out) {
                    fail(self::word((int)$line['item_id']) . ' ' . $c['crate_no'] . ' already had ' . qty($out) . ' ' . self::baseUnit((int)$line['item_id']) . ' sold from it; it cannot hold less than that.');
                }
                if ($out > 0 && ((int)$c['item_id'] !== (int)$line['item_id'] || (int)$c['site_id'] !== $site)) {
                    fail(self::word((int)$c['item_id']) . ' ' . $c['crate_no'] . ' has been sold from: its item and site can no longer change.');
                }
                $no ??= $c['crate_no'];
                self::assertNoFree($no, $id);
                DB::update('crates', [
                    'crate_no' => $no, 'item_id' => (int)$line['item_id'], 'site_id' => $site, 'vendor_id' => $t['vendor_id'], 'received_date' => $t['txn_date'],
                    'pcs' => $r['pcs'], 'qty_in' => $r['qty'], 'unit_cost' => (float)$line['rate'], 'production_date' => $r['prod'], 'expiry_date' => $r['exp'],
                ], 'id = :id', ['id' => $id]);
                DB::run("UPDATE crate_movements SET qty = :q, move_date = :d, site_id = :s WHERE crate_id = :c AND kind = 'receive'", ['q' => $r['qty'], 'd' => $t['txn_date'], 's' => $site, 'c' => $id]);
            } else {
                $no = self::takeNo($no);
                self::assertNoFree($no, null);
                $id = DB::insert('crates', [
                    'crate_no' => $no, 'item_id' => (int)$line['item_id'], 'site_id' => $site, 'vendor_id' => $t['vendor_id'],
                    'receive_txn_id' => (int)$t['id'], 'receive_line_id' => (int)$line['id'], 'allocation_id' => $r['allocation_id'] ?? null,
                    'received_date' => $t['txn_date'], 'pcs' => $r['pcs'], 'qty_in' => $r['qty'], 'qty_left' => $r['qty'], 'unit_cost' => (float)$line['rate'],
                    'production_date' => $r['prod'], 'expiry_date' => $r['exp'], 'status' => 'open', 'created_by' => Auth::id(),
                ]);
                DB::insert('crate_movements', [
                    'crate_id' => $id, 'move_date' => $t['txn_date'], 'kind' => 'receive', 'txn_id' => (int)$t['id'], 'line_id' => (int)$line['id'],
                    'qty' => $r['qty'], 'site_id' => $site, 'created_by' => Auth::id(),
                ]);
            }
            $keep[$id] = 1;
            $touched[$id] = 1;
            $n++;
        }
        foreach ($existing as $id => $c) {
            if (!isset($keep[$id])) {
                self::removeReceived($c, $pairs);
            }
        }
        $pairs[$line['item_id'] . ':' . $site] = 1;
        return $n;
    }

    /** v4: the open crate that already carries a number (any item), or null */
    public static function numberInUse(string $no, ?int $txnId = null): ?array
    {
        $no = trim($no);
        // v15: a document being edited may use again the numbers of the crates it filled itself
        return $no === '' ? null : DB::row("SELECT c.id, c.crate_no, c.item_id, i.code FROM crates c JOIN items i ON i.id = c.item_id WHERE c.crate_no = :n AND c.status = 'open'"
            . ($txnId ? ' AND (c.receive_txn_id IS NULL OR c.receive_txn_id <> :t)' : '') . ' LIMIT 1', ['n' => $no] + ($txnId ? ['t' => $txnId] : []));
    }

    /** Two open crates can never carry the same number (a crate is one physical container) */
    private static function assertNoFree(string $no, ?int $selfId): void
    {
        $clash = DB::row("SELECT c.id, c.item_id, i.code FROM crates c JOIN items i ON i.id = c.item_id WHERE c.crate_no = :n AND c.status = 'open'" . ($selfId ? ' AND c.id <> :id' : '') . ' LIMIT 1',
            ['n' => $no] + ($selfId ? ['id' => $selfId] : []));
        if ($clash) {
            // crates and sacks share one run of numbers: a number is one physical container
            $w = strtolower(self::word((int)$clash['item_id']));
            fail('Number ' . $no . ' is already in use by an open ' . $w . ' of ' . $clash['code'] . '. Use another number, or finish that ' . $w . ' first.');
        }
    }

    /** A crate received by a document that no longer has it: refused once another document took from it */
    private static function removeReceived(array $c, array &$pairs): void
    {
        $used = DB::row('SELECT m.txn_id, m.kind FROM crate_movements m WHERE m.crate_id = :c AND m.kind IN (' . self::sqlKinds(self::CHOSEN_KINDS) . ') AND (m.txn_id IS NULL OR m.txn_id <> :t) LIMIT 1',
            ['c' => $c['id'], 't' => (int)$c['receive_txn_id']]);
        if ($used) {
            $ref = $used['txn_id'] ? Txn::ref(Txn::load((int)$used['txn_id']) ?? ['txn_type' => 'transaction', 'txn_no' => '#' . $used['txn_id']]) : 'another document';
            fail(self::word(isset($c['item_id']) ? (int)$c['item_id'] : null) . ' ' . $c['crate_no'] . ' received on this document was already ' . (['transfer' => 'moved', 'shrink' => 'adjusted for shrinkage', 'shortage' => 'charged as a shortage', 'adjust' => 'adjusted'][$used['kind']] ?? 'sold') . ' on ' . $ref . '. Void or change that document first.');
        }
        $pairs[$c['item_id'] . ':' . $c['site_id']] = 1;
        DB::run('DELETE FROM crates WHERE id = :id', ['id' => $c['id']]);   // its movements go with it
        DB::run('UPDATE supplier_allocation_lines SET receipt_line_id = NULL WHERE receipt_line_id = :l', ['l' => $c['receive_line_id']]);
    }

    /** qty_left and status of a crate, from its movements */
    public static function recompute(int $crateId): void
    {
        $c = DB::row('SELECT * FROM crates WHERE id = :id', ['id' => $crateId]);
        if (!$c) {
            return;
        }
        $out = (float)DB::value('SELECT COALESCE(SUM(qty),0) FROM crate_movements WHERE crate_id = :c AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')', ['c' => $crateId]);
        $left = round(max(0.0, (float)$c['qty_in'] - $out), 4);
        // emptied: sold out, unless what finished it was shrinkage or a shortage (used up)
        $emptied = 'sold';
        if ($left <= self::EPS && in_array((string)DB::value('SELECT kind FROM crate_movements WHERE crate_id = :c AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ') ORDER BY id DESC LIMIT 1',
            ['c' => $crateId]), ['shrink', 'shortage', 'adjust'], true)) {
            $emptied = 'used';
        }
        $status = $c['status'] === 'converted' ? 'converted' : ($left <= self::EPS ? $emptied : 'open');
        DB::update('crates', ['qty_left' => $left, 'status' => $status], 'id = :id', ['id' => $crateId]);
    }

    // ------------------------------------------------------------------ v5: the dates of the stock in crates

    /**
     * The production / expiry date groups a line's crates put stock into ('in') and take it out of ('out'), from what
     * the form sent for the line (the _crates of Txn::save): ['in' => [[prod, exp, qty], ...] | null, 'out' => ...],
     * or null when the line names no crate.
     *  - in: crates received (each crate's own dates);
     *  - out: crates sold from, or charged as shrinkage or shortage (the kilos taken, each in its crate's dates);
     *  - adjust: kilos put back in a crate come in, kilos taken out go out, each in its crate's dates;
     *  - move: whole crates leave one site and arrive at the other in their own dates;
     *  - pack: loose stock leaves in the date group it was taken from ('from'), and arrives in the crates' dates.
     */
    public static function shares(?array $data): ?array
    {
        if (!$data || empty($data['rows']) || !is_array($data['rows'])) {
            return null;
        }
        $dir = (string)($data['dir'] ?? '');
        $in = [];
        $out = [];
        $dates = function (array $r): array {
            if (array_key_exists('prod', $r) || array_key_exists('exp', $r)) {
                return [($r['prod'] ?? null) ?: null, ($r['exp'] ?? null) ?: null];
            }
            $c = !empty($r['id']) ? DB::row('SELECT production_date, expiry_date FROM crates WHERE id = :id', ['id' => (int)$r['id']]) : null;
            return $c ? [$c['production_date'] ?: null, $c['expiry_date'] ?: null] : [null, null];
        };
        // v16: the crate itself (with its date groups), for the rows that name one
        $crate = fn(array $r): ?array => !empty($r['id']) ? DB::row('SELECT id, item_id, production_date, expiry_date, qty_in, qty_left FROM crates WHERE id = :id', ['id' => (int)$r['id']]) : null;
        $packFrom = [];
        foreach ($data['rows'] as $r) {
            $q = round((float)($r['qty'] ?? 0), 4);
            if ($dir === 'pack' && !empty($r['parts']) && is_array($r['parts'])) {
                // v16: a crate filled from two (or more) groups: each part arrives in its dates, leaves its own group
                foreach ($r['parts'] as $pt) {
                    $in[] = [($pt[0] ?? null) ?: null, ($pt[1] ?? null) ?: null, round((float)$pt[2], 4)];
                    [$fp, $fe] = Lots::split((string)($pt[3] ?? '|'));
                    $packFrom[] = [$fp, $fe, round((float)$pt[2], 4)];
                }
            } elseif ($dir === 'in' || $dir === 'pack') {
                $in[] = [($r['prod'] ?? null) ?: null, ($r['exp'] ?? null) ?: null, $q];
            } elseif ($dir === 'out') {
                $c = $crate($r);
                if ($c) {
                    // the kilos come out of the crate's date groups in turn (v16: a crate with two dates)
                    $before = self::takenBefore($c);
                    foreach (self::split(self::parts($c), $before, $q) as $sp) {
                        $out[] = $sp;
                    }
                    self::$sharingRun[(int)$c['id']] = (self::$sharingRun[(int)$c['id']] ?? 0.0) + $q;
                } else {
                    [$p, $e] = $dates($r);
                    $out[] = [$p, $e, $q];
                }
            } elseif ($dir === 'adjust') {
                $c = $crate($r);
                if ($c) {
                    // kilos taken out come from the part being emptied; kilos put back go back into it
                    $before = self::takenBefore($c);
                    if ($q > 0) {
                        foreach (self::split(self::parts($c), $before - $q, $q) as $sp) {
                            $in[] = $sp;
                        }
                    } elseif ($q < 0) {
                        foreach (self::split(self::parts($c), $before, -$q) as $sp) {
                            $out[] = $sp;
                        }
                    }
                    self::$sharingRun[(int)$c['id']] = (self::$sharingRun[(int)$c['id']] ?? 0.0) - $q;
                } else {
                    [$p, $e] = $dates($r);
                    if ($q > 0) {
                        $in[] = [$p, $e, $q];
                    } elseif ($q < 0) {
                        $out[] = [$p, $e, -$q];
                    }
                }
            } elseif ($dir === 'move' && !empty($r['id'])) {
                $c = $crate($r);
                if ($c) {
                    // what it held when it left (v15: a crate moved by this document and sold from since counts as it left)
                    $held = (float)$c['qty_left'];
                    if (self::$sharingTxn && ($mid = DB::value("SELECT id FROM crate_movements WHERE crate_id = :c AND txn_id = :t AND kind = 'transfer' ORDER BY id DESC LIMIT 1",
                            ['c' => $c['id'], 't' => self::$sharingTxn]))) {
                        $held += (float)DB::value('SELECT COALESCE(SUM(qty),0) FROM crate_movements WHERE crate_id = :c AND id > :m AND kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')',
                            ['c' => $c['id'], 'm' => $mid]);
                    }
                    foreach (self::split(self::parts($c), (float)$c['qty_in'] - $held, $held) as $sp) {
                        $in[] = $out[] = $sp;
                    }
                }
            }
        }
        if ($dir === 'pack' && $packFrom) {
            foreach ($packFrom as $pf) {
                $out[] = $pf;
            }
            $plain = array_values(array_filter($data['rows'], fn($r) => empty($r['parts'])));
            if ($plain && !empty($data['from']) && is_array($data['from'])) {
                $out[] = [($data['from'][0] ?? null) ?: null, ($data['from'][1] ?? null) ?: null, round(array_sum(array_map(fn($r) => (float)($r['qty'] ?? 0), $plain)), 4)];
            }
        } elseif ($dir === 'pack' && !empty($data['from']) && is_array($data['from'])) {
            $total = round(array_sum(array_map(fn($l) => $l[2], $in)), 4);
            $out[] = [($data['from'][0] ?? null) ?: null, ($data['from'][1] ?? null) ?: null, $total];
        }
        return ['in' => self::mergeShares($in), 'out' => self::mergeShares($out)];
    }

    /** [[prod, exp, qty], ...] with one entry per date group and nothing at zero; null when empty */
    private static function mergeShares(array $list): ?array
    {
        $m = [];
        foreach ($list as $l) {
            if ((float)$l[2] <= self::EPS) {
                continue;
            }
            $k = Lots::key($l[0], $l[1]);
            $m[$k] = isset($m[$k]) ? [$l[0], $l[1], round($m[$k][2] + (float)$l[2], 4)] : [$l[0], $l[1], round((float)$l[2], 4)];
        }
        return $m ? array_values($m) : null;
    }

    /**
     * The date groups a line's crates move stock in ($incoming) or out of, for Stock::move: from the document being
     * saved (Stock::$crateLots), or, for a line the form did not send crates for (a receipt converted into a bill,
     * history posted again), from the crates and crate movements the line has on file. Null: no crates that way.
     */
    public static function lotShares(int $lineId, bool $incoming): ?array
    {
        if (array_key_exists($lineId, Stock::$crateLots)) {
            $m = Stock::$crateLots[$lineId];
            return $m ? ($m[$incoming ? 'in' : 'out'] ?? null) : null;
        }
        if (!self::ready()) {
            return null;
        }
        // crates made by the line: received in crates, or filled from loose stock (they leave the source in the line's
        // dates; v16: a crate filled from two groups leaves each of them)
        $made = DB::all('SELECT id, production_date, expiry_date, qty_in FROM crates WHERE receive_line_id = :l', ['l' => $lineId]);
        if ($made) {
            $list = [];
            $from = [];
            foreach ($made as $c) {
                $parts = self::parts($c);
                foreach ($parts as $pt) {
                    $list[] = [$pt[0], $pt[1], $pt[2]];
                    if (count($parts) > 1) {
                        [$fp, $fe] = Lots::split((string)($pt[3] ?? '|'));
                        $from[] = [$fp, $fe, $pt[2]];
                    }
                }
            }
            return $incoming ? self::mergeShares($list) : ($from ? self::mergeShares($from) : null);
        }
        $list = [];
        foreach (DB::all('SELECT m.kind, m.qty, c.id, c.production_date, c.expiry_date, c.qty_in,
                                 c.qty_in - COALESCE((SELECT SUM(x.qty) FROM crate_movements x WHERE x.crate_id = m.crate_id AND x.id < m.id
                                                        AND x.kind IN (' . self::sqlKinds(self::TAKE_KINDS) . ')), 0) AS w
                            FROM crate_movements m JOIN crates c ON c.id = m.crate_id
                           WHERE m.line_id = :l AND m.kind IN (\'sale\', \'shrink\', \'shortage\', \'adjust\', \'transfer\')', ['l' => $lineId]) as $r) {
            $q = (float)$r['qty'];
            $parts = self::parts($r);
            $taken = (float)$r['qty_in'] - (float)$r['w'];
            $seg = [];
            if ($r['kind'] === 'transfer') {
                $seg = self::split($parts, $taken, (float)$r['w']);
            } elseif ($r['kind'] === 'adjust') {
                if (($q < 0) === $incoming) {
                    $seg = $q < 0 ? self::split($parts, $taken + $q, -$q) : self::split($parts, $taken, $q);
                }
            } elseif (!$incoming) {
                $seg = self::split($parts, $taken, $q);
            }
            foreach ($seg as $sp) {
                $list[] = $sp;
            }
        }
        return self::mergeShares($list);
    }

    /**
     * The open crates of an item at a site never hold more than the stock on hand there. When they would (stock
     * taken out without naming a crate), the difference is taken from the oldest crates, recorded against $txnId.
     */
    public static function reconcile(int $itemId, int $siteId, ?int $txnId, string $date): void
    {
        $excess = round(self::inCrates($itemId, $siteId) - Stock::bookQty($itemId, $siteId), 4);
        if ($excess <= self::EPS) {
            return;
        }
        $crates = DB::all("SELECT * FROM crates WHERE item_id = :i AND site_id = :s AND status = 'open' ORDER BY (expiry_date IS NULL), expiry_date, received_date, id",
            ['i' => $itemId, 's' => $siteId]);
        // v5: with production and expiry dates kept, the kilos come first out of the crates of the date groups the stock
        // no longer holds (what left took them from those groups), then from the oldest crates
        $over = [];
        if (Lots::itemTracked($itemId)) {
            $stock = [];
            foreach (DB::all('SELECT production_date AS p, expiry_date AS e, SUM(qty) AS q FROM inventory_movements WHERE item_id = :i AND site_id = :s
                               GROUP BY production_date, expiry_date', ['i' => $itemId, 's' => $siteId]) as $r) {
                $stock[Lots::key($r['p'] ?: null, $r['e'] ?: null)] = (float)$r['q'];
            }
            foreach (Lots::crateHeld($itemId, $siteId) as $k => $q) {
                if ($q - ($stock[$k] ?? 0.0) > self::EPS) {
                    $over[$k] = round($q - ($stock[$k] ?? 0.0), 4);
                }
            }
        }
        $take = function (array $c, float $q, string $why) use ($date, $txnId, $siteId, &$excess): void {
            DB::insert('crate_movements', [
                'crate_id' => (int)$c['id'], 'move_date' => $date, 'kind' => 'auto', 'txn_id' => $txnId, 'qty' => $q, 'site_id' => $siteId,
                'note' => $why, 'created_by' => Auth::id(),
            ]);
            self::recompute((int)$c['id']);
            $excess = round($excess - $q, 4);
        };
        $left = [];
        foreach ($crates as $c) {
            $left[(int)$c['id']] = (float)$c['qty_left'];
        }
        if ($over) {
            foreach ($crates as $c) {
                // v16: the date group the crate gives next (a crate with two dates gives its earliest first)
                $next = self::partsLeft($c)[0] ?? [$c['production_date'] ?: null, $c['expiry_date'] ?: null];
                $k = Lots::key($next[0] ?: null, $next[1] ?: null);
                if ($excess <= self::EPS || empty($over[$k]) || $over[$k] <= self::EPS) {
                    continue;
                }
                $q = round(min($excess, $left[(int)$c['id']], $over[$k]), 4);
                if ($q <= self::EPS) {
                    continue;
                }
                $take($c, $q, 'Taken out without naming a crate (from its date group)');
                $left[(int)$c['id']] = round($left[(int)$c['id']] - $q, 4);
                $over[$k] = round($over[$k] - $q, 4);
            }
        }
        foreach ($crates as $c) {
            if ($excess <= self::EPS) {
                break;
            }
            $q = round(min($excess, $left[(int)$c['id']]), 4);
            if ($q <= self::EPS) {
                continue;
            }
            $take($c, $q, 'Taken out without naming a crate (oldest crate first)');
            $left[(int)$c['id']] = round($left[(int)$c['id']] - $q, 4);
        }
    }

    // ------------------------------------------------------------------ converting crates to kilos

    /** Stops following crates: what is left in them stays on hand as loose kilos (or packs). Returns how many. */
    public static function convert(array $crateIds, string $note, ?string $date = null): int
    {
        $date ??= today();
        return DB::tx(function () use ($crateIds, $note, $date) {
            $n = 0;
            foreach (array_unique(array_map('intval', $crateIds)) as $id) {
                $c = DB::row("SELECT c.*, i.code FROM crates c JOIN items i ON i.id = c.item_id WHERE c.id = :id FOR UPDATE", ['id' => $id]);
                if (!$c || $c['status'] !== 'open') {
                    continue;
                }
                if (!Access::siteAllowed((int)$c['site_id'])) {
                    fail('You are not allowed to work with the stock of that site.');
                }
                DB::insert('crate_movements', [
                    'crate_id' => $id, 'move_date' => $date, 'kind' => 'convert', 'qty' => 0, 'site_id' => (int)$c['site_id'],
                    'note' => mb_substr('Converted to ' . self::baseUnit((int)$c['item_id']) . ': ' . qty($c['qty_left']) . ' left loose' . ($note !== '' ? '. ' . $note : ''), 0, 255),
                    'created_by' => Auth::id(),
                ]);
                DB::update('crates', ['status' => 'converted', 'converted_at' => date('Y-m-d H:i:s'), 'converted_by' => Auth::id(), 'convert_note' => $note !== '' ? mb_substr($note, 0, 255) : null],
                    'id = :id', ['id' => $id]);
                Audit::log('crate_convert', 'inv', 'crate', $id, 'Crate ' . $c['crate_no'] . ' (' . $c['code'] . ')', [
                    'reason' => $note !== '' ? $note : 'Converted to loose stock', 'amount' => (float)$c['qty_left'], 'page_key' => 'inv.crate_convert', 'site_id' => (int)$c['site_id'],
                ]);
                $n++;
            }
            return $n;
        });
    }

    // ------------------------------------------------------------------ v4: putting loose stock into crates

    /** "Kilos to Crates", "Packs to Sacks": converting an item's loose base units into its container unit, or '' */
    public static function convertLabel(int $itemId): string
    {
        $u = self::crateUnit($itemId);
        if (!$u) {
            return '';
        }
        return self::plural(self::baseWord((string)$u['base_unit'])) . ' to ' . self::containerName($itemId);
    }

    /** The container of an item, as the screens name it: "Crates", "Sacks" ($plural false: "Crate") */
    public static function containerName(int $itemId, bool $plural = true): string
    {
        $u = self::crateUnit($itemId);
        $w = $u ? self::wordOf((string)$u['name'], (string)$u['code']) : 'Crate';
        return $plural ? self::plural($w) : $w;
    }

    /**
     * v14: the word for one container of a unit: its name without what is in brackets ("Sack (weight varies)" is a
     * "Sack", "Crate (packs vary)" a "Crate"); the code when the unit has no name
     */
    public static function wordOf(string $unitName, string $code = ''): string
    {
        $w = trim((string)preg_replace('/\s*\(.*$/', '', $unitName));
        if ($w === '' || strcasecmp($w, $code) === 0 && strlen($w) <= 4) {
            // a bare code: CRT is a crate, SCK / SK a sack
            $c = strtoupper($code !== '' ? $code : $w);
            $w = ['CRT' => 'Crate', 'CR' => 'Crate', 'SCK' => 'Sack', 'SK' => 'Sack', 'SAK' => 'Sack'][$c] ?? ($w !== '' ? $w : $c);
        }
        return ucfirst($w);
    }

    /** v14: "12 crates and 2 sacks" for a list of crate record ids, each counted by what its item's container is called */
    public static function countText(array $crateIds): string
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $crateIds))));
        if (!$ids) {
            return '0 crates';
        }
        $by = [];
        foreach (DB::all('SELECT item_id FROM crates WHERE id IN (' . implode(',', $ids) . ')') as $r) {
            $w = self::word((int)$r['item_id']);
            $by[$w] = ($by[$w] ?? 0) + 1;
        }
        return self::wordsText($by);
    }

    /**
     * v14: "Crates", or "Crates / sacks" once items are kept in sacks too: the heading of a column that counts both
     * (the words of the container units items use)
     */
    public static function kindsLabel(): string
    {
        static $label = null;
        if ($label === null) {
            $words = [];
            try {
                foreach (DB::all("SELECT DISTINCT u.code, u.name FROM uom_units u JOIN items i ON i.uom_set_id = u.set_id WHERE u.is_variable = 1") as $u) {
                    $words[self::wordOf((string)$u['name'], (string)$u['code'])] = true;
                }
            } catch (Throwable $e) {
                $words = [];
            }
            $list = array_keys($words);
            usort($list, fn($a, $b) => [$a !== 'Crate', $a] <=> [$b !== 'Crate', $b]);
            $label = $list ? implode(' / ', array_map(fn($w, $i) => $i ? strtolower(self::plural($w)) : self::plural($w), $list, array_keys($list))) : 'Crates';
        }
        return $label;
    }

    /** v14: ['Crate' => 12, 'Sack' => 1] as "12 crates and 1 sack" */
    public static function wordsText(array $byWord): string
    {
        $parts = [];
        foreach ($byWord as $w => $n) {
            $parts[] = $n . ' ' . strtolower($n === 1 ? (string)$w : self::plural((string)$w));
        }
        return $parts ? implode(' and ', $parts) : '0 crates';
    }

    /** v14: the plural of a container's word: "Crates", "Sacks" */
    public static function containerPlural(string $one): string
    {
        return self::plural($one);
    }

    /** v14: "Crate" or "Sack" (with $plural "Crates", "Sacks") for an item; "Crate" when the item has no container unit */
    public static function word(?int $itemId, bool $plural = false): string
    {
        return $itemId && self::crateUnit($itemId) ? self::containerName($itemId, $plural) : ($plural ? 'Crates' : 'Crate');
    }

    /** v14: the word for the container a crate record is, by its id */
    private static function wordOfCrate(int $crateId): string
    {
        return self::word((int)DB::value('SELECT item_id FROM crates WHERE id = :c', ['c' => $crateId]));
    }

    private static function baseWord(string $base): string
    {
        $b = strtolower(trim($base));
        if ($b === '' || in_array($b, ['kg', 'kgs', 'kilo', 'kilos', 'kilogram', 'kilograms'], true)) {
            return 'Kilo';
        }
        return ['pc' => 'Piece', 'pcs' => 'Piece', 'g' => 'Gram', 'lb' => 'Pound', 'lbs' => 'Pound', 'l' => 'Liter'][$b] ?? ucfirst($b);
    }

    private static function plural(string $w): string
    {
        if ($w === '' || preg_match('/s$/i', $w)) {
            return $w;
        }
        if (preg_match('/[^aeiou]y$/i', $w)) {
            return substr($w, 0, -1) . 'ies';
        }
        return preg_match('/(ch|sh|x|z)$/i', $w) ? $w . 'es' : $w . 's';
    }

    /**
     * The groups of an item's loose stock at a site that can go into crates: with production and expiry dates kept,
     * one per date group (what the group holds less what its open crates hold); otherwise one group without dates.
     * [['key', 'prod', 'exp', 'qty', 'label', 'status', 'days', 'dated'], ...], oldest first. With $txnId, what that
     * document did is counted back in (it is being edited).
     */
    public static function looseGroups(int $itemId, int $siteId, ?int $txnId = null): array
    {
        $loose = max(0.0, self::looseFor($itemId, $siteId, $txnId));
        $none = ['key' => Lots::key(null, null), 'prod' => null, 'exp' => null, 'label' => 'No production or expiry date', 'status' => 'ok', 'days' => null, 'dated' => false];
        if (!Lots::on() || !Lots::itemTracked($itemId)) {
            return $loose > self::EPS ? [$none + ['qty' => round($loose, 4)]] : [];
        }
        $groups = Lots::forItems([$itemId], $siteId, $txnId)[$itemId] ?? [];
        // the open crates hold their own date group first; kilos in crates whose dates no group has come off the oldest groups
        $inCrates = [];
        foreach (self::open($itemId, $siteId, $txnId) as $c) {
            // v16: a crate with two dates holds kilos of each
            foreach (self::partsLeft($c) as $pl) {
                $k = Lots::key($pl[0], $pl[1]);
                $inCrates[$k] = ($inCrates[$k] ?? 0.0) + (float)$pl[2];
            }
        }
        foreach ($groups as &$g) {
            $take = min((float)$g['qty'], $inCrates[$g['key']] ?? 0.0);
            $g['qty'] = round((float)$g['qty'] - $take, 4);
            if (isset($inCrates[$g['key']])) {
                $inCrates[$g['key']] = round($inCrates[$g['key']] - $take, 4);
            }
        }
        unset($g);
        $rest = array_sum(array_map(fn($v) => max(0.0, $v), $inCrates));
        foreach ($groups as &$g) {
            if ($rest <= self::EPS) {
                break;
            }
            $take = min((float)$g['qty'], $rest);
            $g['qty'] = round((float)$g['qty'] - $take, 4);
            $rest = round($rest - $take, 4);
        }
        unset($g);
        $out = [];
        $sum = 0.0;
        foreach ($groups as $g) {
            // never more than the loose stock of the site in all
            $q = round(min((float)$g['qty'], $loose - $sum), 4);
            if ($q <= self::EPS) {
                continue;
            }
            $sum += $q;
            $dated = $g['prod'] || $g['exp'];
            $out[] = ['key' => $g['key'], 'prod' => $g['prod'], 'exp' => $g['exp'], 'qty' => $q, 'label' => $dated ? Lots::label($g['prod'], $g['exp']) : $none['label'],
                'status' => $g['status'], 'days' => $g['days'], 'dated' => (bool)$dated];
        }
        return $out;
    }

    /**
     * The crates typed in the pack window of a line ($row['crates']: [{no, pcs, qty}], $row['pack_lot']: the group the
     * loose stock comes from, $row['pack_prod'] / $row['pack_exp']: dates typed for a group without dates).
     * $used carries what earlier lines of the same document packed (group and crate numbers), so two lines can not
     * pack the same kilos or use the same number. Returns null when the line packs nothing, else
     * ['dir' => 'pack', 'rows' => [[no, pcs, qty, prod, exp]], 'qty', 'count', 'prod', 'exp', 'key'].
     */
    public static function packRows(array $row, int $itemId, string $label, int $siteId, ?int $txnId, ?string $txnDate, array &$used): ?array
    {
        $raw = $row['crates'] ?? '';
        $list = is_array($raw) ? $raw : (trim((string)$raw) !== '' ? json_decode((string)$raw, true) : null);
        if (!is_array($list) || !$list) {
            return null;
        }
        if (!self::crateUnit($itemId)) {
            fail($label . ' has no container unit (a unit marked "weight varies" in its U/M set): it can not be put into crates.');
        }
        $groups = [];
        foreach (self::looseGroups($itemId, $siteId, $txnId) as $g) {
            $groups[$g['key']] = $g;
        }
        // v16: one group, or several ("key,key"): the crates are filled from them in turn, the earliest expiry first; the
        // crate in which a group runs out takes the rest from the next one and holds both dates
        $keys = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($row['pack_lot'] ?? ''))), fn($k) => $k !== '')));
        if (!$keys && count($groups) === 1) {
            $keys = [(string)array_key_first($groups)];
        }
        $unit = self::baseUnit($itemId);
        $site = (string)DB::value('SELECT name FROM sites WHERE id = :s', ['s' => $siteId]);
        if (!$keys || array_diff($keys, array_keys($groups))) {
            fail($label . ': ' . ($groups ? 'choose the production / expiry group the loose stock comes from' . ($keys ? ' again (the loose stock has changed)' : '') : 'there is no loose stock of it at ' . $site . ' to put into ' . strtolower(self::containerName($itemId))) . '.');
        }
        usort($keys, fn($a, $b) => [$groups[$a]['exp'] === null, (string)$groups[$a]['exp'], $groups[$a]['prod'] === null, (string)$groups[$a]['prod']]
            <=> [$groups[$b]['exp'] === null, (string)$groups[$b]['exp'], $groups[$b]['prod'] === null, (string)$groups[$b]['prod']]);
        // the dates each group's kilos take in the crates: its own, or the dates typed for stock without dates
        $to = [];
        foreach ($keys as $k) {
            if ($groups[$k]['dated']) {
                $to[$k] = [$groups[$k]['prod'], $groups[$k]['exp']];
            } else {
                $tp = Lots::date($row['pack_prod'] ?? '', 'production date');
                $te = Lots::date($row['pack_exp'] ?? '', 'expiry date');
                Lots::check($tp, $te, $label, false, $txnDate);
                $to[$k] = [$tp, $te];
            }
        }
        // what each group still has for these crates (earlier lines of the document took their share)
        $avail = [];
        foreach ($keys as $k) {
            $avail[$k] = round((float)$groups[$k]['qty'] - (float)($used['qty'][$itemId . '@' . $siteId . '#' . $k] ?? 0.0), 4);
        }
        $g = $groups[$keys[0]];
        [$prod, $exp] = $to[$keys[0]];
        $rows = [];
        $total = 0.0;
        foreach (array_values($list) as $i => $c) {
            $q = round(to_num($c['qty'] ?? 0), 4);
            $no = mb_substr(trim((string)($c['no'] ?? '')), 0, 30);
            if ($q <= 0 && $no === '') {
                continue;
            }
            $name = self::containerName($itemId, false) . ' ' . ($no !== '' ? $no : '#' . ($i + 1));
            if ($q <= 0) {
                fail('Type the weight of ' . strtolower($name) . ' of ' . $label . '.');
            }
            if ($no !== '') {
                $k = mb_strtolower($no);
                if (isset($used['nos'][$k])) {
                    fail(self::word($itemId) . ' number ' . $no . ' is typed twice on this document.');
                }
                $used['nos'][$k] = 1;
                if ($clash = self::numberInUse($no, $txnId)) {
                    $w = strtolower(self::word((int)$clash['item_id']));
                    fail('Number ' . $no . ' is already in use by an open ' . $w . ' of ' . $clash['code'] . '. Use another number, or finish that ' . $w . ' first.');
                }
            }
            // v16: filled from the groups in turn
            $parts = [];
            $need = $q;
            foreach ($keys as $k) {
                if ($need <= self::EPS) {
                    break;
                }
                $take = round(min($need, max(0.0, $avail[$k])), 4);
                if ($take <= self::EPS) {
                    continue;
                }
                $parts[] = [$to[$k][0], $to[$k][1], $take, $k];
                $avail[$k] = round($avail[$k] - $take, 4);
                $need = round($need - $take, 4);
            }
            if ($need > self::EPS) {
                $all = array_sum(array_map(fn($k) => (float)$groups[$k]['qty'] - (float)($used['qty'][$itemId . '@' . $siteId . '#' . $k] ?? 0.0), $keys));
                fail($label . ': only ' . self::fig($all, $unit) . ' ' . $unit . ' is loose at ' . $site . ' in ' . (count($keys) === 1 ? ($g['dated'] ? 'the group ' . $g['label'] : 'it') : 'the ' . count($keys) . ' groups chosen')
                    . ', and the ' . strtolower(self::containerName($itemId)) . ' hold more. Lower the weights' . (count($groups) > count($keys) ? ', or tick another group' : '') . '.');
            }
            $rows[] = ['no' => $no, 'pcs' => max(0.0, round(to_num($c['pcs'] ?? 0), 2)), 'qty' => $q, 'prod' => $parts[0][0], 'exp' => $parts[0][1], 'parts' => $parts];
            $total += $q;
        }
        if (!$rows) {
            return null;
        }
        // v8: the kilos each group gives are counted per site (a dispatch may pack the same item at two sites)
        foreach ($rows as $r) {
            foreach ($r['parts'] as $pt) {
                $uk = $itemId . '@' . $siteId . '#' . $pt[3];
                $used['qty'][$uk] = round(($used['qty'][$uk] ?? 0.0) + $pt[2], 4);
            }
        }
        // a crate with one date carries no parts (its dates are the crate's)
        foreach ($rows as &$r) {
            if (count($r['parts']) < 2) {
                $r['from'] = $r['parts'][0][3];
                unset($r['parts']);
            }
        }
        unset($r);
        return ['dir' => 'pack', 'rows' => $rows, 'qty' => round($total, 4), 'count' => count($rows), 'prod' => $prod, 'exp' => $exp, 'key' => $keys[0], 'keys' => $keys];
    }

    /** v15: a crate filled from loose stock is typed again just as it was filled (number, weight, heads and dates) */
    private static function samePacked(array $c, array $r): bool
    {
        // v16: and the same date groups (a crate with two dates)
        $mine = array_map(fn($p) => ($p[0] ?? '') . '|' . ($p[1] ?? '') . '=' . number_format((float)$p[2], 4, '.', ''), self::parts($c));
        $typed = !empty($r['parts']) ? array_map(fn($p) => ($p[0] ?? '') . '|' . ($p[1] ?? '') . '=' . number_format((float)$p[2], 4, '.', ''), $r['parts'])
            : [($r['prod'] ?? '') . '|' . ($r['exp'] ?? '') . '=' . number_format(round((float)($r['qty'] ?? 0), 4), 4, '.', '')];
        return mb_strtolower(trim((string)($r['no'] ?? ''))) === mb_strtolower((string)$c['crate_no'])
            && abs(round((float)($r['qty'] ?? 0), 4) - (float)$c['qty_in']) <= self::EPS
            && abs(round((float)($r['pcs'] ?? 0), 2) - (float)$c['pcs']) < 0.005
            && (string)($r['prod'] ?? '') === (string)($c['production_date'] ?? '')
            && (string)($r['exp'] ?? '') === (string)($c['expiry_date'] ?? '')
            && $mine === $typed;
    }

    /** One crate made from loose stock, with its 'pack' movement. Returns its id. */
    private static function makePacked(int $itemId, int $siteId, array $r, float $unitCost, string $date, ?int $txnId, ?int $lineId, string $note): int
    {
        $no = self::takeNo(($r['no'] ?? '') !== '' ? (string)$r['no'] : null);
        self::assertNoFree($no, null);
        $id = DB::insert('crates', [
            'crate_no' => $no, 'item_id' => $itemId, 'site_id' => $siteId, 'vendor_id' => null,
            'receive_txn_id' => $txnId, 'receive_line_id' => $lineId, 'received_date' => $date, 'pcs' => (float)($r['pcs'] ?? 0),
            'qty_in' => (float)$r['qty'], 'qty_left' => (float)$r['qty'], 'unit_cost' => $unitCost,
            'production_date' => $r['prod'] ?: null, 'expiry_date' => $r['exp'] ?: null, 'status' => 'open', 'created_by' => Auth::id(),
        ]);
        DB::insert('crate_movements', [
            'crate_id' => $id, 'move_date' => $date, 'kind' => 'pack', 'txn_id' => $txnId, 'line_id' => $lineId,
            'qty' => (float)$r['qty'], 'site_id' => $siteId, 'note' => mb_substr($note, 0, 255), 'created_by' => Auth::id(),
        ]);
        // v16: a crate filled from two (or more) groups: the kilos of each date in it, in the order they come out
        if (!empty($r['parts']) && count($r['parts']) > 1 && self::partsReady()) {
            foreach (array_values($r['parts']) as $i => $pt) {
                DB::insert('crate_parts', ['crate_id' => $id, 'seq' => $i + 1, 'production_date' => $pt[0] ?: null, 'expiry_date' => $pt[1] ?: null,
                    'qty' => round((float)$pt[2], 4), 'from_lot' => isset($pt[3]) ? mb_substr((string)$pt[3], 0, 25) : null]);
            }
            unset(self::$partsCache[DB::databaseName() . ':' . $id]);
        }
        return $id;
    }

    /**
     * Convert Kilos to Crates: loose stock of a site put into crates where it is (no document; nothing is posted, the
     * quantity and value on hand stay the same). $data is what packRows() returned. Returns the number of crates.
     */
    public static function packAt(int $itemId, int $siteId, array $data, string $note, string $date): int
    {
        return DB::tx(function () use ($itemId, $siteId, $data, $note, $date) {
            if (!Access::siteAllowed($siteId)) {
                fail('You are not allowed to work with the stock of that site.');
            }
            DB::row('SELECT id FROM items WHERE id = :i FOR UPDATE', ['i' => $itemId]);
            // checked again inside the transaction: the loose stock may have moved since the page was opened
            // v16: each group chosen (a crate may take kilos of two of them)
            $need = [];
            foreach ($data['rows'] as $r) {
                foreach (!empty($r['parts']) ? $r['parts'] : [[null, null, (float)$r['qty'], $r['from'] ?? $data['key']]] as $pt) {
                    $need[(string)$pt[3]] = ($need[(string)$pt[3]] ?? 0.0) + (float)$pt[2];
                }
            }
            $unit = self::baseUnit($itemId);
            $have = [];
            foreach (self::looseGroups($itemId, $siteId) as $g) {
                $have[$g['key']] = (float)$g['qty'];
            }
            foreach ($need as $k => $q) {
                if ($q > ($have[$k] ?? 0.0) + self::EPS) {
                    fail('Only ' . self::fig($have[$k] ?? 0.0, $unit) . ' ' . $unit . ' of ' . (count($need) > 1 ? 'one of the groups chosen' : 'that group') . ' is loose now. Open the window again and lower the weights.');
                }
            }
            $cost = TransferClosing::unitCost($itemId);
            $n = 0;
            foreach ($data['rows'] as $r) {
                $cid = self::makePacked($itemId, $siteId, $r, $cost, $date, null, null, 'Packed from loose stock' . ($note !== '' ? '. ' . $note : ''));
                self::recompute($cid);
                $n++;
            }
            $code = (string)DB::value('SELECT code FROM items WHERE id = :i', ['i' => $itemId]);
            Audit::log('crate_pack', 'inv', 'item', $itemId, $code . ': ' . $n . ' ' . strtolower(self::containerName($itemId, $n !== 1)) . ' packed', [
                'reason' => $note !== '' ? $note : 'Loose stock put into crates', 'amount' => (float)$data['qty'], 'page_key' => 'inv.crate_pack', 'site_id' => $siteId,
            ]);
            self::reconcile($itemId, $siteId, null, $date);
            return $n;
        });
    }

    // ------------------------------------------------------------------ showing crates

    /** The crates of a document's lines: line id => [crate rows with the quantity the line put in or took] */
    public static function forTxn(int $txnId): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        // w_before: what the crate held just before this movement (a transfer shows the weight it went with, even
        // after the crate was sold at the site it went to)
        foreach (DB::all("SELECT m.line_id, m.qty, m.whole, m.kind, c.id AS crate_id, c.crate_no, c.pcs, c.qty_in, c.qty_left, c.production_date, c.expiry_date, c.status, c.receive_txn_id,
                                 c.qty_in - COALESCE((SELECT SUM(x.qty) FROM crate_movements x WHERE x.crate_id = m.crate_id AND x.id < m.id
                                                       AND x.kind IN (" . self::sqlKinds(self::TAKE_KINDS) . ")), 0) AS w_before
                            FROM crate_movements m JOIN crates c ON c.id = m.crate_id
                           WHERE m.txn_id = :t AND m.kind IN ('receive'," . self::sqlKinds(self::CHOSEN_KINDS) . ") ORDER BY m.line_id, m.id", ['t' => $txnId]) as $r) {
            $out[(int)$r['line_id']][] = $r;
        }
        return $out;
    }

    /** What the crate window of a line starts with on a form being edited (JSON for the hidden field) */
    public static function formValue(array $rows, string $dir): string
    {
        $list = [];
        foreach ($rows as $r) {
            if ($dir === 'in') {
                $list[] = ['id' => (int)$r['crate_id'], 'no' => (string)$r['crate_no'], 'pcs' => (float)$r['pcs'], 'qty' => (float)$r['qty'],
                    'prod' => $r['production_date'] ?: '', 'exp' => $r['expiry_date'] ?: ''];
            } elseif ($dir === 'adjust') {
                $list[] = ['id' => (int)$r['crate_id'], 'qty' => round(-(float)$r['qty'], 4), 'no' => (string)$r['crate_no']];
            } else {
                $list[] = ['id' => (int)$r['crate_id'], 'qty' => (float)$r['qty'], 'no' => (string)$r['crate_no']];
            }
        }
        return $list ? json_encode($list) : '';
    }

    /** "3 crates (36.12 kg)"; v14: "3 sacks (73.80 kg)" with the word Sack */
    public static function summary(int $count, float $qty, string $unit, string $word = 'Crate'): string
    {
        return $count . ' ' . strtolower($count === 1 ? $word : self::plural($word)) . ' (' . qty($qty) . ' ' . $unit . ')';
    }

    /** A crate figure in its base unit: weights always with two decimals (12.30 kg), counts as they are (40 packs) */
    public static function fig($v, ?string $base): string
    {
        $b = strtolower(trim((string)$base));
        if ($b === '' || in_array($b, ['kg', 'kgs', 'kilo', 'kilos', 'g', 'lb', 'lbs'], true) || str_contains($b, 'kilo')) {
            return number_format(round((float)$v, 2), 2);
        }
        return qty(round((float)$v, 4));
    }

    /** v3: what a movement did to the crate, signed: +12.87 received, -6.00 sold, +0.50 adjusted up, '' moved or converted */
    public static function signedFig(array $m, ?string $base): string
    {
        $q = (float)$m['qty'];
        if ($m['kind'] === 'receive' || $m['kind'] === 'pack') {
            return '+' . self::fig($q, $base);
        }
        if (!in_array($m['kind'], self::TAKE_KINDS, true) || abs($q) <= self::EPS) {
            return '';
        }
        return ($q < 0 ? '+' : '-') . self::fig(abs($q), $base);
    }

    public static function statusText(string $status): string
    {
        return ['open' => 'Open', 'sold' => 'Sold out', 'converted' => 'Converted to kilos', 'used' => 'Used up (adjusted, shrinkage or shortage)'][$status] ?? ucfirst($status);
    }

    public static function kindText(string $kind): string
    {
        return ['receive' => 'Received', 'sale' => 'Sold', 'auto' => 'Taken automatically', 'transfer' => 'Moved', 'convert' => 'Converted to kilos',
            'shrink' => 'Shrinkage', 'shortage' => 'Shortage charged', 'adjust' => 'Adjusted', 'pack' => 'Packed from loose stock', 'dates' => 'Dates given'][$kind] ?? ucfirst($kind);
    }
}
