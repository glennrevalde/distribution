<?php
declare(strict_types=1);

/**
 * v12: what a DSP / cashier asks the warehouses for, how the dispatcher allocates it, and what was dispatched.
 *
 * A DSP is a selling point: a site (an outlet, a van store) and the cashier or salesman who runs it (the site's
 * sales representative). The DSP asks the warehouses for stock for a date (Inventory > Dispatch Requests): one
 * request per site and date, each item in any unit of its U/M set (kg, pack, a box of 20 packs, a sack of 25 kg,
 * crates). The dispatcher allocates every request of the date to the warehouses (Inventory > Dispatch Allocation).
 * On Dispatch Inventory a click on a request fills the items, the warehouses, the crates and the quantities; the
 * dispatch saved is linked to the request, and the request less what was dispatched is the Unserved Dispatch
 * Requests report (the sales the stock could have made).
 *
 * The stock of an item at a site is in two pools: its crates (counted by the crate) and its loose stock. A crate
 * unit asks for crates; every other unit is a view of the loose stock: 2 boxes of 20 packs are 40 packs. The
 * figures of a unit are the pool's figures divided by the unit's factor, so what one DSP asks for in boxes shows
 * on another's packs.
 *
 * The status of a request is worked out: Submitted, Allocated (the dispatcher allocated it), Partly dispatched,
 * Dispatched (everything asked for was sent), or Cancelled (kept as it was, the only status stored besides
 * submitted).
 */
final class DispatchRequests
{
    public const SEQ = 'dispatch_request';
    private const EPS = 0.00005;
    private const MEASURES = ['kg', 'kgs', 'kilo', 'kilos', 'kilogram', 'kilograms', 'g', 'gram', 'grams', 'lb', 'lbs', 'oz', 'l', 'liter', 'liters', 'litre',
        'ml', 'gal', 'm', 'cm', 'meter', 'meters'];

    private static ?bool $ready = null;
    private static array $unitCache = [];

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::value('SELECT COUNT(*) FROM dispatch_request_txns WHERE 1 = 0');
                DB::value('SELECT COUNT(*) FROM dispatch_allocations WHERE 1 = 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function flush(): void
    {
        self::$ready = null;
        self::$unitCache = [];
    }

    // ------------------------------------------------------------------ sites, DSPs and items

    /** The warehouses the stock comes from: the active sites of type Warehouse, id => name */
    public static function warehouses(): array
    {
        return DB::pairs("SELECT id, name FROM sites WHERE is_active = 1 AND site_type = 'warehouse' ORDER BY id");
    }

    /**
     * The sites a request can be for, id => name: every active outlet, van, stockroom or other site; and, v13, a site
     * kept as a Warehouse (the type a new site starts with) that is run by a DSP: one with a DSP / cashier answerable
     * on the Inventory Site List, or a POS terminal. Never the damaged stock.
     */
    public static function dspSites(bool $allowedOnly = true): array
    {
        $out = DB::pairs("SELECT s.id, s.name FROM sites s
                           WHERE s.is_active = 1 AND s.site_type <> 'damaged'
                             AND (s.site_type <> 'warehouse' OR s.sales_rep_id IS NOT NULL
                                  OR EXISTS (SELECT 1 FROM pos_terminals t WHERE t.site_id = s.id AND t.is_active = 1))
                           ORDER BY s.id");
        return $allowedOnly ? array_filter($out, fn($id) => Access::siteAllowed((int)$id), ARRAY_FILTER_USE_KEY) : $out;
    }

    /** v13: the warehouses a request of a site takes stock from: the warehouses but the site itself */
    public static function sourcesFor(int $siteId): array
    {
        $wh = self::warehouses();
        unset($wh[$siteId]);
        return $wh;
    }

    /**
     * v13: why a user has no site to request stock for, in a sentence for the page: their sites are all warehouses,
     * or the damaged stock, or they have none
     */
    public static function whyNoSite(): string
    {
        $ids = Access::siteIds();
        if ($ids === []) {
            return 'Your user has no inventory site to work at. An administrator can tick the outlet or van you work at on your user (System Administration > User Accounts > Inventory sites the user may work at).';
        }
        $mine = $ids === null ? [] : DB::pairs('SELECT name, site_type FROM sites WHERE is_active = 1 AND id IN ' . DB::in('wn', $ids)[0], DB::in('wn', $ids)[1]);
        if ($mine) {
            return 'The sites your user works at (' . implode(', ', array_keys($mine)) . ') are kept as warehouses or damaged stock on the Inventory Site List. '
                . 'Set the Type of the outlet to Retail store or of the van to Van store, or name its DSP / cashier answerable there.';
        }
        return 'There is no outlet or van on the Inventory Site List yet. Add one (Type Retail store or Van store), or name the DSP / cashier answerable of a site.';
    }

    /** The DSP / cashier of a site: its sales representative ['id', 'name', 'rep_type', 'user_id'] or null */
    public static function dspOf(?int $siteId): ?array
    {
        if (!$siteId) {
            return null;
        }
        return DB::row('SELECT r.id, r.name, r.rep_type, r.user_id FROM sites s JOIN sales_reps r ON r.id = s.sales_rep_id WHERE s.id = :s', ['s' => $siteId]) ?: null;
    }

    /** "Naga Outlet (Ella Ramos)": the site, and its DSP when it has one */
    public static function siteLabel(int $siteId, ?string $siteName = null, ?string $dspName = null): string
    {
        $siteName ??= (string)DB::value('SELECT name FROM sites WHERE id = :s', ['s' => $siteId]);
        if ($dspName === null) {
            $dspName = (string)(self::dspOf($siteId)['name'] ?? '');
        }
        return $siteName . ($dspName !== '' ? ' (' . $dspName . ')' : '');
    }

    /**
     * The people a report can be filtered by: every active person of the Sales Rep List (a DSP may be kept there as a
     * van salesman, a cashier or a sales representative), and anyone named on a request; id => name
     */
    public static function dsps(): array
    {
        return DB::pairs("SELECT r.id, r.name FROM sales_reps r
                           WHERE r.is_active = 1 OR r.id IN (SELECT sales_rep_id FROM dispatch_requests WHERE sales_rep_id IS NOT NULL)
                           ORDER BY r.name");
    }

    /**
     * v13: the users who work a POS counter and are not on the Sales Rep List yet (a cashier set up only as a user):
     * active users with a POS site, or with a role that rings up sales (POS Register). [['id', 'name', 'site_id'], ...]
     */
    public static function posUsers(): array
    {
        return DB::all("SELECT u.id, COALESCE(NULLIF(u.full_name, ''), u.username) AS name, u.pos_default_site_id AS site_id
                          FROM users u
                         WHERE u.status = 'active' AND u.is_platform = 0
                           AND NOT EXISTS (SELECT 1 FROM sales_reps r WHERE r.user_id = u.id)
                           AND (u.pos_default_site_id IS NOT NULL
                                OR EXISTS (SELECT 1 FROM user_roles ur JOIN roles ro ON ro.id = ur.role_id AND ro.is_admin = 0
                                             JOIN role_page_access a ON a.role_id = ur.role_id AND a.allowed = 1 AND a.can_create = 1
                                             JOIN pages p ON p.id = a.page_id AND p.page_key = 'pos.register'
                                            WHERE ur.user_id = u.id))
                         ORDER BY 2");
    }

    /**
     * v13: the choices of the DSP / cashier box, by group: the van salesmen, cashiers and people answerable for a site;
     * the other sales representatives; the POS users not on the Sales Rep List yet ("u12": they are added to it when
     * chosen). [group => [value => label]]
     */
    public static function dspChoices(): array
    {
        $groups = ['DSPs and cashiers' => [], 'Sales representatives' => [], 'POS users not on the Sales Rep List yet' => []];
        $assigned = array_flip(array_map('intval', DB::column('SELECT DISTINCT sales_rep_id FROM sites WHERE sales_rep_id IS NOT NULL')));
        foreach (DB::all('SELECT id, name, rep_type FROM sales_reps WHERE is_active = 1 ORDER BY name') as $r) {
            $dsp = in_array((string)$r['rep_type'], ['cashier', 'van'], true) || isset($assigned[(int)$r['id']]);
            $groups[$dsp ? 'DSPs and cashiers' : 'Sales representatives'][(string)(int)$r['id']] = $r['name'] . ' (' . SalesReps::typeText($r['rep_type']) . ')';
        }
        foreach (self::posUsers() as $u) {
            $groups['POS users not on the Sales Rep List yet']['u' . (int)$u['id']] = $u['name'] . ' (POS user)';
        }
        return array_filter($groups);
    }

    /**
     * v13: the DSP a request of a site starts with: the person answerable for the site (Inventory Site List); else the
     * person of the user whose POS site it is, or that user; else the person of the user placing the request, or that
     * user when they work a POS counter. A value of dspChoices(), or '' when there is no one.
     */
    public static function suggestDsp(int $siteId): string
    {
        $rep = (int)DB::value('SELECT r.id FROM sites s JOIN sales_reps r ON r.id = s.sales_rep_id AND r.is_active = 1 WHERE s.id = :s', ['s' => $siteId]);
        if ($rep) {
            return (string)$rep;
        }
        $rep = (int)DB::value("SELECT r.id FROM users u JOIN sales_reps r ON r.user_id = u.id AND r.is_active = 1
                                WHERE u.pos_default_site_id = :s AND u.status = 'active' ORDER BY r.id LIMIT 1", ['s' => $siteId]);
        if ($rep) {
            return (string)$rep;
        }
        $pos = self::posUsers();
        foreach ($pos as $u) {
            if ((int)$u['site_id'] === $siteId) {
                return 'u' . (int)$u['id'];
            }
        }
        $uid = (int)Auth::id();
        if ($uid) {
            $rep = (int)DB::value('SELECT id FROM sales_reps WHERE user_id = :u AND is_active = 1 ORDER BY id LIMIT 1', ['u' => $uid]);
            if ($rep) {
                return (string)$rep;
            }
            foreach ($pos as $u) {
                if ((int)$u['id'] === $uid) {
                    return 'u' . $uid;
                }
            }
        }
        return '';
    }

    /**
     * v13: the sales rep id of a DSP / cashier box value. A POS user ("u12") is put on the Sales Rep List (as a van
     * salesman for a van site, else a cashier, linked to the user; a person of the same name not linked to anyone is
     * linked instead), so the request, the reports and the shortages all know the person by one record.
     * Returns [rep id or null, the name added to the Sales Rep List or null].
     */
    public static function resolveDsp(string $value, int $siteId): array
    {
        $value = trim($value);
        if ($value === '') {
            return [null, null];
        }
        if (ctype_digit($value)) {
            $id = (int)DB::value('SELECT id FROM sales_reps WHERE id = :id', ['id' => (int)$value]);
            if (!$id) {
                fail('The DSP / cashier chosen is not on the Sales Rep List any more. Choose again.');
            }
            return [$id, null];
        }
        if (!preg_match('/^u(\d+)$/', $value, $m)) {
            fail('Choose the DSP / cashier from the list.');
        }
        $u = DB::row("SELECT id, COALESCE(NULLIF(full_name, ''), username) AS name FROM users WHERE id = :id AND status = 'active'", ['id' => (int)$m[1]]);
        if (!$u) {
            fail('The user chosen as DSP / cashier is not active. Choose again.');
        }
        $have = (int)DB::value('SELECT id FROM sales_reps WHERE user_id = :u ORDER BY is_active DESC, id LIMIT 1', ['u' => (int)$u['id']]);
        if ($have) {
            return [$have, null];
        }
        $name = mb_substr(trim((string)$u['name']), 0, 80);
        $same = DB::row('SELECT id, user_id FROM sales_reps WHERE LOWER(name) = LOWER(:n) LIMIT 1', ['n' => $name]);
        if ($same && !$same['user_id']) {
            DB::update('sales_reps', ['user_id' => (int)$u['id'], 'is_active' => 1], 'id = :id', ['id' => (int)$same['id']]);
            Audit::log('edit', 'coa', 'sales_reps', (int)$same['id'], $name, ['page_key' => 'inv.dispatch_requests',
                'reason' => 'Linked to the user ' . $name . ', chosen as DSP / cashier on a dispatch request']);
            return [(int)$same['id'], null];
        }
        if ($same) {
            $name = mb_substr($name . ' (' . $u['id'] . ')', 0, 80);
        }
        $type = DB::value('SELECT site_type FROM sites WHERE id = :s', ['s' => $siteId]) === 'van' ? 'van' : 'cashier';
        $id = DB::insert('sales_reps', ['name' => $name, 'rep_type' => $type, 'user_id' => (int)$u['id'], 'commission_pct' => 0, 'is_active' => 1]);
        Audit::log('create', 'coa', 'sales_reps', $id, $name, ['page_key' => 'inv.dispatch_requests',
            'reason' => 'Added to the Sales Rep List as ' . SalesReps::typeText($type) . ': the POS user chosen as DSP / cashier on a dispatch request']);
        SalesReps::ensureCustomer($id);
        return [$id, $name];
    }

    /** The site a user asks for first: the site they run, their POS site, or the first DSP site they may use */
    public static function defaultSite(array $sites): ?int
    {
        $uid = Auth::id();
        if ($uid) {
            foreach (DB::column('SELECT s.id FROM sites s JOIN sales_reps r ON r.id = s.sales_rep_id WHERE r.user_id = :u ORDER BY s.id', ['u' => $uid]) as $sid) {
                if (isset($sites[(int)$sid])) {
                    return (int)$sid;
                }
            }
            $pos = (int)DB::value('SELECT pos_default_site_id FROM users WHERE id = :u', ['u' => $uid]);
            if ($pos && isset($sites[$pos])) {
                return $pos;
            }
        }
        return $sites ? (int)array_key_first($sites) : null;
    }

    /** The items a request lists: active inventory and assembly items, by category; id => ['id', 'code', 'name', 'cat', 'base'] */
    public static function items(array $alsoIds = []): array
    {
        $sql = "SELECT i.id, i.code, i.name, COALESCE(c.name, '') AS cat, COALESCE(NULLIF(us.base_unit, ''), NULLIF(i.unit, ''), '') AS base
                  FROM items i LEFT JOIN item_categories c ON c.id = i.category_id LEFT JOIN uom_sets us ON us.id = i.uom_set_id
                 WHERE i.item_type IN ('inventory', 'assembly') AND (i.is_active = 1";
        $p = [];
        $alsoIds = array_values(array_unique(array_filter(array_map('intval', $alsoIds))));
        if ($alsoIds) {
            [$in, $p] = DB::in('dri', $alsoIds);
            $sql .= " OR i.id IN $in";
        }
        $out = [];
        foreach (DB::all($sql . ") ORDER BY (c.name IS NULL), c.name, i.code", $p) as $r) {
            $out[(int)$r['id']] = ['id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'], 'cat' => (string)$r['cat'], 'base' => (string)$r['base']];
        }
        return $out;
    }

    /** An item's code, name and base unit (cached) */
    public static function item(int $id): array
    {
        static $c = [];
        return $c[$id] ??= (DB::row("SELECT i.code, i.name, COALESCE(NULLIF(us.base_unit, ''), NULLIF(i.unit, ''), '') AS unit
                                      FROM items i LEFT JOIN uom_sets us ON us.id = i.uom_set_id WHERE i.id = :i", ['i' => $id])
            ?: ['code' => '#' . $id, 'name' => '', 'unit' => '']);
    }

    /** A base unit counted in fractions (kg, liter ...): the others go in whole numbers */
    public static function isMeasure(string $unit): bool
    {
        return in_array(strtolower(trim($unit)), self::MEASURES, true);
    }

    /**
     * The units a request can ask an item in: its base unit, its bigger units (a box of 20 packs, a sack of 25 kg)
     * and its crate unit. Smaller units (grams, milliliters) are left out.
     * item id => [uom id => ['uom_id', 'code', 'name', 'factor', 'crate' (bool), 'whole' (bool), 'base' (the base unit)]]
     * in the order: the base unit, the bigger units, the crates.
     */
    public static function units(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        $need = array_values(array_filter($ids, fn($i) => !isset(self::$unitCache[$i])));
        if ($need) {
            [$in, $p] = DB::in('dru', $need);
            $items = DB::all("SELECT i.id, i.uom_set_id, COALESCE(NULLIF(us.base_unit, ''), NULLIF(i.unit, ''), '') AS base, i.unit
                                FROM items i LEFT JOIN uom_sets us ON us.id = i.uom_set_id WHERE i.id IN $in", $p);
            $sets = array_values(array_unique(array_filter(array_map(fn($r) => (int)$r['uom_set_id'], $items))));
            $bySet = [];
            if ($sets) {
                [$in2, $p2] = DB::in('drs', $sets);
                foreach (DB::all("SELECT id, set_id, code, name, factor, is_variable, is_base, sort_order FROM uom_units WHERE set_id IN $in2 ORDER BY set_id, sort_order, id", $p2) as $u) {
                    $bySet[(int)$u['set_id']][] = $u;
                }
            }
            foreach ($items as $it) {
                $iid = (int)$it['id'];
                $base = (string)$it['base'];
                $rows = [];
                $crates = [];
                $bigger = [];
                foreach ($bySet[(int)$it['uom_set_id']] ?? [] as $u) {
                    $f = (float)$u['factor'];
                    $row = ['uom_id' => (int)$u['id'], 'code' => (string)$u['code'], 'name' => (string)$u['name'], 'factor' => $f, 'crate' => (int)$u['is_variable'] === 1,
                        'base' => $base];
                    if ($row['crate']) {
                        $row['factor'] = 1.0;
                        $row['whole'] = true;
                        // v14: what the container is called: Crate / Crates, Sack / Sacks
                        $row['one'] = Crates::wordOf($row['name'], $row['code']);
                        $row['many'] = Crates::containerPlural($row['one']);
                        $crates[] = $row;
                    } elseif ((int)$u['is_base'] === 1) {
                        $row['factor'] = 1.0;
                        $row['whole'] = !self::isMeasure($base);
                        $rows[] = $row;
                    } elseif ($f > 1.0 + 0.0000001) {
                        $row['whole'] = true;
                        $bigger[] = $row;
                    }
                }
                if (!$rows) {
                    // no U/M set (or none marked as the base): the item's own unit
                    $rows[] = ['uom_id' => 0, 'code' => $base !== '' ? $base : 'unit', 'name' => $base !== '' ? $base : 'unit', 'factor' => 1.0, 'crate' => false,
                        'whole' => !self::isMeasure($base), 'base' => $base];
                }
                usort($bigger, fn($a, $b) => $a['factor'] <=> $b['factor']);
                $out = [];
                foreach (array_merge($rows, $bigger, $crates) as $r) {
                    $out[$r['uom_id']] = $r;
                }
                self::$unitCache[$iid] = $out;
            }
        }
        $res = [];
        foreach ($ids as $i) {
            $res[$i] = self::$unitCache[$i] ?? [];
        }
        return $res;
    }

    /** "crates" ("sacks"), or the unit's code; a unit's word in a sentence ("3 box", "2 crates", "1 sack") */
    public static function unitWord(array $u, float $q = 2): string
    {
        if (!empty($u['crate'])) {
            return strtolower(abs($q - 1) < self::EPS ? (string)($u['one'] ?? 'Crate') : (string)($u['many'] ?? 'Crates'));
        }
        return (string)$u['code'];
    }

    /** v14: the key of a unit on the forms and in their totals: "crates", "sacks", or the unit's code */
    public static function unitKey(array $u): string
    {
        return !empty($u['crate']) ? strtolower((string)($u['many'] ?? 'Crates')) : (string)$u['code'];
    }

    /**
     * A quantity as the forms show it in a unit: crates whole; a bigger whole unit (a box of 20 packs, a dozen) in the
     * whole units there are ($whole, for what is on hand) or to two decimals; a bigger measure (a sack of 25 kg) to two
     * decimals; the base unit as it is
     */
    public static function fig(float $v, array $u, bool $whole = true): string
    {
        if (!empty($u['crate'])) {
            return qty(round($v, 4));
        }
        if (abs((float)($u['factor'] ?? 1) - 1) > self::EPS) {
            return qty($whole && !empty($u['whole']) && $v >= 0 ? floor($v + self::EPS) : round($v, 2));
        }
        return qty(round($v, 4));
    }

    /** "Box of 20 packs" style label of a unit for the rows of the forms */
    public static function unitLabel(array $u): string
    {
        if (!empty($u['crate'])) {
            return (string)($u['many'] ?? 'Crates');
        }
        $name = trim((string)$u['name']);
        return $name !== '' ? $name : (string)$u['code'];
    }

    /**
     * What the sites hold: [item id][site id] => ['loose' => base units out of crates, 'crates' => open crates,
     * 'crate_qty' => base units in them]
     */
    public static function stock(array $itemIds, array $siteIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds))));
        $out = [];
        if (!$itemIds || !$siteIds) {
            return $out;
        }
        [$ii, $pi] = DB::in('dsi', $itemIds);
        [$si, $ps] = DB::in('dss', $siteIds);
        foreach (DB::all("SELECT item_id, site_id, qty_on_hand FROM item_site_stock WHERE item_id IN $ii AND site_id IN $si", $pi + $ps) as $r) {
            $out[(int)$r['item_id']][(int)$r['site_id']] = ['loose' => (float)$r['qty_on_hand'], 'crates' => 0, 'crate_qty' => 0.0];
        }
        if (Crates::ready()) {
            foreach (DB::all("SELECT item_id, site_id, COUNT(*) AS n, COALESCE(SUM(qty_left), 0) AS q FROM crates WHERE status = 'open' AND item_id IN $ii AND site_id IN $si GROUP BY item_id, site_id", $pi + $ps) as $c) {
                $cell = &$out[(int)$c['item_id']][(int)$c['site_id']];
                $cell ??= ['loose' => 0.0, 'crates' => 0, 'crate_qty' => 0.0];
                $cell['crates'] = (int)$c['n'];
                $cell['crate_qty'] = (float)$c['q'];
                $cell['loose'] -= (float)$c['q'];
                unset($cell);
            }
        }
        foreach ($out as &$bySite) {
            foreach ($bySite as &$cell) {
                $cell['loose'] = round(max(0.0, $cell['loose']), 4);
                $cell['crate_qty'] = round($cell['crate_qty'], 4);
            }
            unset($cell);
        }
        unset($bySite);
        return $out;
    }

    /** A pool figure of a cell in a unit: crates counted, loose stock divided by the unit's factor */
    public static function inUnit(array $cell, array $u): float
    {
        return !empty($u['crate']) ? (float)($cell['crates'] ?? 0) : round((float)($cell['loose'] ?? 0) / max((float)$u['factor'], 0.000001), 4);
    }

    // ------------------------------------------------------------------ requests

    /** The request with its lines and allocations, or null */
    public static function load(int $id): ?array
    {
        $r = DB::row('SELECT d.*, s.name AS site_name, rep.name AS dsp_name, u.full_name AS requested_name, au.full_name AS allocated_name
                        FROM dispatch_requests d JOIN sites s ON s.id = d.site_id LEFT JOIN sales_reps rep ON rep.id = COALESCE(d.sales_rep_id, s.sales_rep_id)
                        LEFT JOIN users u ON u.id = d.requested_by LEFT JOIN users au ON au.id = d.allocated_by WHERE d.id = :id', ['id' => $id]);
        if (!$r) {
            return null;
        }
        return self::withLines([$r])[0];
    }

    /** The request of a site for a date (a cancelled one too), or null */
    public static function find(int $siteId, string $date): ?array
    {
        $id = DB::value('SELECT id FROM dispatch_requests WHERE site_id = :s AND request_date = :d', ['s' => $siteId, 'd' => $date]);
        return $id ? self::load((int)$id) : null;
    }

    /** The requests of a date, not cancelled, in the order of their sites */
    public static function forDate(string $date): array
    {
        $rows = DB::all("SELECT d.*, s.name AS site_name, rep.name AS dsp_name, u.full_name AS requested_name, au.full_name AS allocated_name
                           FROM dispatch_requests d JOIN sites s ON s.id = d.site_id LEFT JOIN sales_reps rep ON rep.id = COALESCE(d.sales_rep_id, s.sales_rep_id)
                           LEFT JOIN users u ON u.id = d.requested_by LEFT JOIN users au ON au.id = d.allocated_by
                          WHERE d.request_date = :d AND d.status <> 'cancelled' ORDER BY s.id", ['d' => $date]);
        return self::withLines($rows);
    }

    /** lines: [item][uom] => ['qty', 'code', 'factor', 'crate']; alloc: [item][uom][site] => qty */
    private static function withLines(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        [$in, $p] = DB::in('drq', $ids);
        $lines = [];
        // in the order of the item list (category, then code), each item's units from the smallest, crates last
        foreach (DB::all("SELECT l.* FROM dispatch_request_lines l JOIN items i ON i.id = l.item_id LEFT JOIN item_categories c ON c.id = i.category_id
                           WHERE l.request_id IN $in ORDER BY l.request_id, (c.name IS NULL), c.name, i.code, l.is_crate, l.factor, l.id", $p) as $l) {
            $lines[(int)$l['request_id']][(int)$l['item_id']][(int)$l['uom_id']] = ['qty' => (float)$l['qty'], 'code' => (string)$l['unit_code'],
                'factor' => (float)$l['factor'], 'crate' => (int)$l['is_crate'] === 1];
        }
        $alloc = [];
        foreach (DB::all("SELECT * FROM dispatch_allocations WHERE request_id IN $in AND qty > 0", $p) as $a) {
            $alloc[(int)$a['request_id']][(int)$a['item_id']][(int)$a['uom_id']][(int)$a['from_site_id']] = (float)$a['qty'];
        }
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['site_id'] = (int)$r['site_id'];
            $r['lines'] = $lines[$r['id']] ?? [];
            $r['alloc'] = $alloc[$r['id']] ?? [];
            $r['label'] = self::siteLabel($r['site_id'], (string)$r['site_name'], (string)($r['dsp_name'] ?? ''));
        }
        unset($r);
        return $rows;
    }

    /**
     * What the other requests of the date still wait for, by pool: [item id] => ['loose' => base units, 'crates' => n,
     * 'who' => ["Van Store 1: 2 box", ...]]. What was already dispatched to them has left the warehouses' stock, so it
     * is not counted again.
     */
    public static function others(string $date, ?int $exceptId): array
    {
        $out = [];
        $reqs = array_values(array_filter(self::forDate($date), fn($r) => !$exceptId || $r['id'] !== $exceptId));
        $disp = self::dispatched(array_map(fn($r) => $r['id'], $reqs));
        foreach ($reqs as $r) {
            $served = self::served($r, $disp[$r['id']] ?? []);
            foreach ($r['lines'] as $iid => $byUnit) {
                foreach ($byUnit as $uid => $l) {
                    $left = round($l['qty'] - (float)($served[$iid][$uid] ?? 0), 4);
                    if ($left <= self::EPS) {
                        continue;
                    }
                    $cell = &$out[$iid];
                    $cell ??= ['loose' => 0.0, 'crates' => 0.0, 'who' => []];
                    if ($l['crate']) {
                        $cell['crates'] += $left;
                    } else {
                        $cell['loose'] += $left * $l['factor'];
                    }
                    $unit = fn(float $q) => $l['crate'] ? strtolower(Crates::word($iid, abs($q - 1) >= self::EPS)) : $l['code'];
                    $cell['who'][] = $r['site_name'] . ': ' . qty($left) . ' ' . $unit($left)
                        . ($left < $l['qty'] - self::EPS ? ' (of ' . qty($l['qty']) . ', the rest sent)' : '');
                    unset($cell);
                }
            }
        }
        return $out;
    }

    /**
     * Checks and saves a request: $lines [item id => [uom id => qty]]. A new one takes the next number; the DSP of
     * the site is kept with it. Returns the request id.
     */
    /**
     * Saves a request. $dsp is the DSP / cashier box (a value of dspChoices(); null keeps the person answerable for the
     * site); $setSiteDsp also makes that person the one answerable for the site when the site has no one yet.
     * self::$saved tells the page what else was done (a person added to the Sales Rep List, the site given its DSP).
     */
    public static array $saved = [];

    public static function save(?array $req, int $siteId, string $date, array $lines, ?string $memo, ?string $dsp = null, bool $setSiteDsp = false): int
    {
        self::$saved = [];
        $sites = self::dspSites();
        if (!isset($sites[$siteId])) {
            fail('Choose the site the stock is for (Request for).');
        }
        if ($req && self::hasDispatch($req['id'])) {
            fail('Request ' . $req['request_no'] . ' has already been dispatched (in part or in full): it can not be changed. Ask the dispatcher for anything more.');
        }
        $clash = DB::row('SELECT id, request_no, status FROM dispatch_requests WHERE site_id = :s AND request_date = :d', ['s' => $siteId, 'd' => $date]);
        if ($clash && (!$req || (int)$clash['id'] !== $req['id']) && $clash['status'] !== 'cancelled') {
            fail($sites[$siteId] . ' already has request ' . $clash['request_no'] . ' for ' . fdate($date) . ': open it and press Edit Submitted Request.');
        }
        $units = self::units(array_keys($lines));
        $keep = [];
        foreach ($lines as $iid => $byUnit) {
            $iid = (int)$iid;
            $code = self::item($iid)['code'];
            foreach ((array)$byUnit as $uid => $q) {
                $uid = (int)$uid;
                $raw = trim((string)$q);
                if ($raw === '') {
                    continue;
                }
                $q = to_num($raw);
                if ($q < 0) {
                    fail($code . ': type a quantity of 0 or more.');
                }
                if ($q <= 0) {
                    continue;
                }
                $u = $units[$iid][$uid] ?? null;
                if (!$u) {
                    fail($code . ': that unit is not in its U/M set any more. Open the request again.');
                }
                if ($u['whole'] && abs($q - round($q)) > self::EPS) {
                    fail($code . ': ask for whole ' . self::unitWord($u) . ' (' . qty($q) . ' was typed).');
                }
                $keep[] = ['item_id' => $iid, 'uom_id' => $uid, 'unit_code' => $u['crate'] ? 'crates' : $u['code'], 'factor' => $u['factor'], 'is_crate' => $u['crate'] ? 1 : 0, 'qty' => round($q, 4)];
            }
        }
        if (!$keep) {
            fail('Type the quantity of at least one item in Place request.');
        }
        $memo = $memo !== null && trim($memo) !== '' ? mb_substr(trim($memo), 0, 255) : null;
        if ($dsp === null) {
            $dsp = self::suggestDsp($siteId);
        } elseif (trim($dsp) === '' && DB::value('SELECT 1 FROM sales_reps WHERE is_active = 1 LIMIT 1')) {
            fail('Choose the DSP / cashier the stock is for.');
        }
        return DB::tx(function () use ($req, $clash, $siteId, $date, $keep, $dsp, $setSiteDsp, $memo) {
            [$repId, $added] = self::resolveDsp((string)$dsp, $siteId);
            if ($added !== null) {
                self::$saved['added'] = $added;
            }
            if ($repId && $setSiteDsp && !DB::value('SELECT sales_rep_id FROM sites WHERE id = :s', ['s' => $siteId])) {
                DB::update('sites', ['sales_rep_id' => $repId], 'id = :id', ['id' => $siteId]);
                $sname = (string)DB::value('SELECT name FROM sites WHERE id = :s', ['s' => $siteId]);
                Audit::log('edit', 'inv', 'site', $siteId, $sname, ['page_key' => 'inv.dispatch_requests',
                    'reason' => 'DSP / cashier answerable set to ' . DB::value('SELECT name FROM sales_reps WHERE id = :r', ['r' => $repId]) . ' from a dispatch request']);
                self::$saved['site'] = $sname;
            }
            $dsp = $repId ? ['id' => $repId] : null;
            $now = date('Y-m-d H:i:s');
            if ($req || ($clash && $clash['status'] === 'cancelled')) {
                $id = $req ? $req['id'] : (int)$clash['id'];
                $old = $req ?: self::load($id);
                DB::update('dispatch_requests', ['site_id' => $siteId, 'request_date' => $date, 'sales_rep_id' => $dsp['id'] ?? null, 'memo' => $memo, 'status' => 'submitted',
                    'updated_by' => Auth::id(), 'updated_at' => $now, 'cancelled_by' => null, 'cancelled_at' => null], 'id = :id', ['id' => $id]);
                DB::run('DELETE FROM dispatch_request_lines WHERE request_id = :r', ['r' => $id]);
                $action = $req ? 'update' : 'create';
                $no = (string)$old['request_no'];
            } else {
                $no = Seq::next(self::SEQ);
                $id = DB::insert('dispatch_requests', ['request_no' => $no, 'request_date' => $date, 'site_id' => $siteId, 'sales_rep_id' => $dsp['id'] ?? null, 'status' => 'submitted',
                    'memo' => $memo, 'requested_by' => Auth::id(), 'submitted_at' => $now]);
                $action = 'create';
            }
            foreach ($keep as $l) {
                DB::insert('dispatch_request_lines', $l + ['request_id' => $id]);
            }
            // an allocation of a unit no longer asked for goes with it
            DB::run('DELETE a FROM dispatch_allocations a LEFT JOIN dispatch_request_lines l ON l.request_id = a.request_id AND l.item_id = a.item_id AND l.uom_id = a.uom_id
                      WHERE a.request_id = :r AND l.id IS NULL', ['r' => $id]);
            Audit::log($action, 'inv', 'dispatch_request', $id, $no, ['page_key' => 'inv.dispatch_requests', 'site_id' => $siteId,
                'reason' => count($keep) . ' line(s) for ' . fdate($date)]);
            return (int)$id;
        });
    }

    public static function cancel(array $req, string $reason): void
    {
        if (self::hasDispatch($req['id'])) {
            fail('Request ' . $req['request_no'] . ' has been dispatched (in part or in full): it can not be cancelled.');
        }
        DB::update('dispatch_requests', ['status' => 'cancelled', 'cancelled_by' => Auth::id(), 'cancelled_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $req['id']]);
        DB::run('DELETE FROM dispatch_allocations WHERE request_id = :r', ['r' => $req['id']]);
        Audit::log('cancel', 'inv', 'dispatch_request', $req['id'], (string)$req['request_no'], ['page_key' => 'inv.dispatch_requests', 'site_id' => $req['site_id'], 'reason' => $reason ?: null]);
    }

    // ------------------------------------------------------------------ dispatches made for the requests

    /** Is an Inventory Dispatch (not voided) linked to the request? */
    public static function hasDispatch(int $reqId): bool
    {
        return (bool)DB::value("SELECT 1 FROM dispatch_request_txns x JOIN transactions t ON t.id = x.txn_id
                                 WHERE x.request_id = :r AND t.is_voided = 0 AND t.txn_type = 'inventory_dispatch' LIMIT 1", ['r' => $reqId]);
    }

    /** The dispatches of a request: [id, txn_no, txn_date, is_voided] */
    public static function dispatches(int $reqId): array
    {
        return DB::all("SELECT t.id, t.txn_no, t.txn_date, t.is_voided FROM dispatch_request_txns x JOIN transactions t ON t.id = x.txn_id
                         WHERE x.request_id = :r AND t.txn_type = 'inventory_dispatch' ORDER BY t.txn_date, t.id", ['r' => $reqId]);
    }

    /** The request a dispatch was made for, or null */
    public static function forDispatch(int $txnId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $id = DB::value('SELECT request_id FROM dispatch_request_txns WHERE txn_id = :t ORDER BY request_id LIMIT 1', ['t' => $txnId]);
        return $id ? self::load((int)$id) : null;
    }

    /**
     * What was dispatched for the requests, by the sites it left:
     * [request id][item id][site id] => ['crates' => n, 'loose' => base units sent out of crates, 'crate_qty' => base units in the crates]
     */
    public static function dispatched(array $reqIds): array
    {
        $reqIds = array_values(array_unique(array_filter(array_map('intval', $reqIds))));
        $out = [];
        if (!$reqIds) {
            return $out;
        }
        [$in, $p] = DB::in('drd', $reqIds);
        $rows = DB::all("SELECT x.request_id, l.item_id, COALESCE(l.site_id, t.site_id) AS site_id,
                                SUM(CASE WHEN u.is_variable = 1 THEN 1 ELSE 0 END) AS crates,
                                SUM(CASE WHEN u.is_variable = 1 THEN 0 ELSE l.qty END) AS loose,
                                SUM(CASE WHEN u.is_variable = 1 THEN l.qty ELSE 0 END) AS crate_qty
                           FROM dispatch_request_txns x
                           JOIN transactions t ON t.id = x.txn_id AND t.txn_type = 'inventory_dispatch' AND t.is_voided = 0
                           JOIN transaction_lines l ON l.txn_id = t.id AND l.item_id IS NOT NULL
                           LEFT JOIN uom_units u ON u.id = l.uom_id
                          WHERE x.request_id IN $in
                          GROUP BY x.request_id, l.item_id, COALESCE(l.site_id, t.site_id)", $p);
        foreach ($rows as $r) {
            $out[(int)$r['request_id']][(int)$r['item_id']][(int)$r['site_id']] = ['crates' => (int)$r['crates'], 'loose' => round((float)$r['loose'], 4), 'crate_qty' => round((float)$r['crate_qty'], 4)];
        }
        return $out;
    }

    /**
     * What each line of a request was sent, in its own unit: [item id][uom id] => qty. The crates sent go to the crate
     * lines; the loose stock sent goes to the other lines, the bigger units first (2 boxes of 20 before loose packs).
     * $disp: the request's part of dispatched().
     */
    public static function served(array $req, array $disp): array
    {
        $out = [];
        foreach ($req['lines'] as $iid => $byUnit) {
            $crates = 0.0;
            $loose = 0.0;
            foreach ($disp[$iid] ?? [] as $d) {
                $crates += $d['crates'];
                $loose += $d['loose'];
            }
            $order = $byUnit;
            uksort($order, fn($a, $b) => ($order[$b]['factor'] <=> $order[$a]['factor']) ?: ($a <=> $b));
            foreach ($order as $uid => $l) {
                if ($l['crate']) {
                    $got = min($l['qty'], $crates);
                    $crates -= $got;
                } else {
                    $got = min($l['qty'], $loose / max($l['factor'], 0.000001));
                    if (!self::isMeasure((string)$l['code']) && $l['factor'] > 1) {
                        // a box goes whole: the packs left over are loose packs
                        $got = min($l['qty'], floor($got + self::EPS));
                    }
                    $loose -= $got * $l['factor'];
                }
                $out[$iid][$uid] = round(max(0.0, $got), 4);
            }
            // loose stock left over after the bigger units goes back to the smallest loose line asked for
            if ($loose > self::EPS) {
                $small = null;
                foreach ($order as $uid => $l) {
                    if (!$l['crate']) {
                        $small = $uid;
                    }
                }
                if ($small !== null) {
                    $l = $byUnit[$small];
                    $out[$iid][$small] = round(min($l['qty'], $out[$iid][$small] + $loose / max($l['factor'], 0.000001)), 4);
                }
            }
        }
        return $out;
    }

    /**
     * Base units (crates for a crate pool) a request's allocation still has to send from each warehouse:
     * [item id][site id] => ['crates' => n, 'loose' => base units]. The allocation less what its dispatches sent.
     */
    public static function outstanding(array $req, array $disp): array
    {
        $out = [];
        foreach ($req['alloc'] as $iid => $byUnit) {
            foreach ($byUnit as $uid => $bySite) {
                $l = $req['lines'][$iid][$uid] ?? null;
                if (!$l) {
                    continue;
                }
                foreach ($bySite as $sid => $q) {
                    $cell = &$out[$iid][$sid];
                    $cell ??= ['crates' => 0.0, 'loose' => 0.0];
                    if ($l['crate']) {
                        $cell['crates'] += $q;
                    } else {
                        $cell['loose'] += $q * $l['factor'];
                    }
                    unset($cell);
                }
            }
        }
        foreach ($out as $iid => &$bySite) {
            foreach ($bySite as $sid => &$cell) {
                $d = $disp[$iid][$sid] ?? ['crates' => 0, 'loose' => 0.0];
                $cell['crates'] = max(0.0, round($cell['crates'] - $d['crates'], 4));
                $cell['loose'] = max(0.0, round($cell['loose'] - $d['loose'], 4));
            }
            unset($cell);
        }
        unset($bySite);
        return $out;
    }

    /**
     * The status of a request: submitted, allocated, partly (dispatched in part), dispatched (everything asked for
     * was sent) or cancelled. $disp: the request's part of dispatched() (looked up when not given).
     */
    public static function status(array $req, ?array $disp = null): string
    {
        if ($req['status'] === 'cancelled') {
            return 'cancelled';
        }
        $disp ??= self::dispatched([$req['id']])[$req['id']] ?? [];
        if ($disp) {
            $served = self::served($req, $disp);
            foreach ($req['lines'] as $iid => $byUnit) {
                foreach ($byUnit as $uid => $l) {
                    if ($l['qty'] - ($served[$iid][$uid] ?? 0) > self::EPS) {
                        return 'partly';
                    }
                }
            }
            return 'dispatched';
        }
        return $req['alloc'] ? 'allocated' : 'submitted';
    }

    public static function statusText(string $s): string
    {
        return ['submitted' => 'Submitted', 'allocated' => 'Allocated', 'partly' => 'Partly dispatched', 'dispatched' => 'Dispatched', 'cancelled' => 'Cancelled'][$s] ?? ucfirst($s);
    }

    // ------------------------------------------------------------------ the allocation

    /**
     * Saves the dispatcher's allocation of the requests of a date: $alloc [request id][item id][uom id][site id] => qty.
     * Each warehouse can only give what it holds: its crates by the crate, its loose stock in base units, less
     * what the allocations of the date still have to send from it (what was dispatched is already off the shelf).
     */
    public static function saveAllocation(string $date, array $alloc): int
    {
        $reqs = [];
        foreach (self::forDate($date) as $r) {
            $reqs[$r['id']] = $r;
        }
        $wh = self::warehouses();
        $disp = self::dispatched(array_keys($reqs));
        $new = [];
        $itemIds = [];
        foreach ($alloc as $rid => $byItem) {
            $rid = (int)$rid;
            if (!isset($reqs[$rid])) {
                fail('A request on the form is no longer open for ' . fdate($date) . '. Open the allocation again.');
            }
            foreach ((array)$byItem as $iid => $byUnit) {
                $iid = (int)$iid;
                foreach ((array)$byUnit as $uid => $bySite) {
                    $uid = (int)$uid;
                    $l = $reqs[$rid]['lines'][$iid][$uid] ?? null;
                    foreach ((array)$bySite as $sid => $q) {
                        $sid = (int)$sid;
                        $raw = trim((string)$q);
                        if ($raw === '') {
                            continue;
                        }
                        $q = round(to_num($raw), 4);
                        $code = self::item($iid)['code'];
                        if ($q < 0) {
                            fail($code . ': type an allocation of 0 or more.');
                        }
                        if ($q <= 0) {
                            continue;
                        }
                        if (!$l) {
                            fail($code . ' is no longer on request ' . $reqs[$rid]['request_no'] . '. Open the allocation again.');
                        }
                        if (!isset($wh[$sid]) || ($sid === (int)$reqs[$rid]['site_id'] && $q > self::EPS)) {
                            fail($code . ': stock can only be allocated from a warehouse' . ($sid === (int)$reqs[$rid]['site_id'] ? ' other than ' . $reqs[$rid]['site_name'] . ' itself' : '') . '.');
                        }
                        $u = self::units([$iid])[$iid][$uid] ?? ['whole' => $l['crate'], 'crate' => $l['crate'], 'code' => $l['code']];
                        if (!empty($u['whole']) && abs($q - round($q)) > self::EPS) {
                            fail($code . ' for ' . $reqs[$rid]['site_name'] . ': allocate whole ' . ($l['crate'] ? strtolower(Crates::word($iid, true)) : $l['code']) . ' (' . qty($q) . ' was typed).');
                        }
                        $new[$rid][$iid][$uid][$sid] = $q;
                        $itemIds[$iid] = 1;
                    }
                }
            }
        }
        // what each warehouse is asked to give, in each pool, against what it holds
        $stock = self::stock(array_keys($itemIds), array_keys($wh));
        $need = [];
        foreach ($reqs as $rid => $r) {
            $r['alloc'] = $new[$rid] ?? [];
            foreach (self::outstanding($r, $disp[$rid] ?? []) as $iid => $bySite) {
                foreach ($bySite as $sid => $c) {
                    $need[$iid][$sid]['crates'] = ($need[$iid][$sid]['crates'] ?? 0) + $c['crates'];
                    $need[$iid][$sid]['loose'] = ($need[$iid][$sid]['loose'] ?? 0) + $c['loose'];
                }
            }
        }
        $negOk = Settings::get('allow_negative_stock') === '1';
        foreach ($need as $iid => $bySite) {
            foreach ($bySite as $sid => $c) {
                $have = $stock[$iid][$sid] ?? ['crates' => 0, 'loose' => 0.0];
                $code = self::item($iid)['code'];
                if ($c['crates'] > $have['crates'] + self::EPS) {
                    fail($code . ': ' . $wh[$sid] . ' has ' . $have['crates'] . ' ' . strtolower(Crates::word($iid, $have['crates'] !== 1)) . ' left; ' . qty($c['crates']) . ' are allocated from it.');
                }
                if (!$negOk && $c['loose'] > $have['loose'] + 0.001) {
                    $base = self::item($iid)['unit'];
                    fail($code . ': ' . $wh[$sid] . ' has ' . qty($have['loose']) . ' ' . $base . ' out of crates; ' . qty($c['loose']) . ' are allocated from it.');
                }
            }
        }
        DB::tx(function () use ($reqs, $new, $date) {
            $now = date('Y-m-d H:i:s');
            foreach ($reqs as $rid => $r) {
                $before = json_encode($r['alloc']);
                $after = json_encode($new[$rid] ?? []);
                DB::run('DELETE FROM dispatch_allocations WHERE request_id = :r', ['r' => $rid]);
                foreach ($new[$rid] ?? [] as $iid => $byUnit) {
                    foreach ($byUnit as $uid => $bySite) {
                        foreach ($bySite as $sid => $q) {
                            DB::insert('dispatch_allocations', ['request_id' => $rid, 'item_id' => $iid, 'uom_id' => $uid, 'from_site_id' => $sid, 'qty' => $q]);
                        }
                    }
                }
                if ($before !== $after) {
                    DB::update('dispatch_requests', ['allocated_by' => isset($new[$rid]) ? Auth::id() : null, 'allocated_at' => isset($new[$rid]) ? $now : null], 'id = :id', ['id' => $rid]);
                    Audit::log('allocate', 'inv', 'dispatch_request', $rid, (string)$r['request_no'], ['page_key' => 'inv.dispatch_alloc', 'site_id' => $r['site_id'],
                        'reason' => 'Allocation for ' . fdate($date)]);
                }
            }
        });
        return count($new);
    }

    // ------------------------------------------------------------------ preparing the dispatch

    /**
     * Dispatch Inventory lines for what a request's allocation still has to send: one line per item and warehouse
     * for the loose stock (its date groups filled oldest first when dates are kept) and one for the crates (the
     * oldest crates of the warehouse picked whole). ['rows' => [...], 'from' => [site ids], 'short' => ["WCK-FC at
     * Naga Cold Storage: 2 crates of 3", ...]]
     */
    public static function prefill(array $req): array
    {
        $disp = self::dispatched([$req['id']])[$req['id']] ?? [];
        $rows = [];
        $from = [];
        $short = [];
        $lotOn = Lots::on();
        $names = DB::pairs('SELECT id, name FROM sites');
        foreach (self::outstanding($req, $disp) as $iid => $bySite) {
            $code = self::item($iid)['code'];
            foreach ($bySite as $sid => $c) {
                $n = (int)round($c['crates']);
                if ($n > 0) {
                    $list = [];
                    foreach (Crates::open($iid, $sid) as $cr) {
                        if (count($list) >= $n) {
                            break;
                        }
                        $list[] = ['id' => (int)$cr['id'], 'qty' => round((float)$cr['qty_left'], 4), 'no' => (string)$cr['crate_no']];
                    }
                    if ($list) {
                        $rows[] = ['item_id' => $iid, 'site_id' => $sid, 'qty' => (string)round(array_sum(array_column($list, 'qty')), 4), 'crates' => json_encode($list)];
                        $from[$sid] = 1;
                    }
                    if (count($list) < $n) {
                        $short[] = $code . ' at ' . ($names[$sid] ?? 'the warehouse') . ': ' . count($list) . ' of ' . $n . ' ' . strtolower(Crates::word($iid, $n !== 1)) . ' ' . (count($list) === 1 ? 'is' : 'are') . ' there';
                    }
                }
                $q = round($c['loose'], 4);
                if ($q > self::EPS) {
                    $row = ['item_id' => $iid, 'site_id' => $sid, 'qty' => rtrim(rtrim(number_format($q, 4, '.', ''), '0'), '.')];
                    if ($lotOn && Lots::itemTracked($iid)) {
                        // the oldest date groups first, expired stock left out
                        $left = $q;
                        $row['lots'] = [];
                        foreach (Lots::forItems([$iid], $sid, null, true)[$iid] ?? [] as $g) {
                            if ($left <= self::EPS) {
                                break;
                            }
                            if (($g['status'] ?? '') === 'expired' || (float)$g['qty'] <= self::EPS) {
                                continue;
                            }
                            $take = round(min($left, (float)$g['qty']), 4);
                            $row['lots'][$g['key']] = $take;
                            $left = round($left - $take, 4);
                        }
                        if ($left > self::EPS) {
                            $short[] = $code . ' at ' . ($names[$sid] ?? 'the warehouse') . ': ' . qty($q - $left) . ' of ' . qty($q) . ' ' . self::item($iid)['unit'] . ' are there with good dates';
                        }
                        if (!$row['lots']) {
                            continue;
                        }
                        $row['qty'] = '';
                    }
                    $rows[] = $row;
                    $from[$sid] = 1;
                }
            }
        }
        return ['rows' => $rows, 'from' => array_keys($from), 'short' => $short];
    }

    /**
     * Links a saved dispatch to its request: the one it was prepared from, else the request of the To site for the
     * dispatch's date. A link to a request of another site (the To site was changed) is let go.
     */
    public static function linkDispatch(int $txnId, ?int $reqId, int $toSite, string $date): ?int
    {
        if (!self::ready()) {
            return null;
        }
        DB::run('DELETE x FROM dispatch_request_txns x JOIN dispatch_requests d ON d.id = x.request_id WHERE x.txn_id = :t AND d.site_id <> :s', ['t' => $txnId, 's' => $toSite]);
        if ($reqId) {
            $ok = DB::value("SELECT id FROM dispatch_requests WHERE id = :r AND site_id = :s AND status <> 'cancelled'", ['r' => $reqId, 's' => $toSite]);
            $reqId = $ok ? (int)$ok : null;
        }
        if (!$reqId) {
            $reqId = (int)DB::value('SELECT request_id FROM dispatch_request_txns WHERE txn_id = :t LIMIT 1', ['t' => $txnId]) ?: null;
        }
        if (!$reqId) {
            $reqId = (int)DB::value("SELECT id FROM dispatch_requests WHERE site_id = :s AND request_date = :d AND status <> 'cancelled'", ['s' => $toSite, 'd' => $date]) ?: null;
        }
        if ($reqId) {
            DB::run('INSERT IGNORE INTO dispatch_request_txns (request_id, txn_id, linked_at) VALUES (:r, :t, :n)', ['r' => $reqId, 't' => $txnId, 'n' => date('Y-m-d H:i:s')]);
        }
        return $reqId;
    }

    /**
     * The requests whose allocation still has something to send, for Dispatch Inventory: the date and the days before
     * (up to a week), newest first. [request + 'out' => outstanding(), 'crates' => n, 'loose' => [unit => qty], 'items' => n]
     */
    public static function toDispatch(string $date, int $days = 7): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = DB::all("SELECT d.*, s.name AS site_name, rep.name AS dsp_name, u.full_name AS requested_name, au.full_name AS allocated_name
                           FROM dispatch_requests d JOIN sites s ON s.id = d.site_id LEFT JOIN sales_reps rep ON rep.id = COALESCE(d.sales_rep_id, s.sales_rep_id)
                           LEFT JOIN users u ON u.id = d.requested_by LEFT JOIN users au ON au.id = d.allocated_by
                          WHERE d.status <> 'cancelled' AND d.request_date BETWEEN :f AND :t
                            AND EXISTS (SELECT 1 FROM dispatch_allocations a WHERE a.request_id = d.id AND a.qty > 0)
                          ORDER BY d.request_date DESC, s.id", ['f' => date('Y-m-d', strtotime($date . ' -' . $days . ' days')), 't' => $date]);
        $rows = array_values(array_filter(self::withLines($rows), fn($r) => Access::siteAllowed($r['site_id'])));
        $disp = self::dispatched(array_map(fn($r) => $r['id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $o = self::outstanding($r, $disp[$r['id']] ?? []);
            $crates = 0.0;
            $loose = [];
            $boxes = [];
            $items = 0;
            foreach ($o as $iid => $bySite) {
                $any = false;
                foreach ($bySite as $c) {
                    if ($c['crates'] > self::EPS || $c['loose'] > self::EPS) {
                        $any = true;
                    }
                    $crates += $c['crates'];
                    if ($c['crates'] > self::EPS) {
                        // v14: crates and sacks counted apart
                        $w = Crates::word((int)$iid);
                        $boxes[$w] = ($boxes[$w] ?? 0) + $c['crates'];
                    }
                    if ($c['loose'] > self::EPS) {
                        $u = self::item($iid)['unit'];
                        $loose[$u] = ($loose[$u] ?? 0) + $c['loose'];
                    }
                }
                $items += $any ? 1 : 0;
            }
            if (!$items) {
                continue;
            }
            $r['out'] = $o;
            $r['crates'] = $crates;
            $r['containers'] = $boxes;
            $r['loose'] = $loose;
            $r['items'] = $items;
            $r['dispatched'] = !empty($disp[$r['id']]);
            $out[] = $r;
        }
        return $out;
    }

    /** "12 crates, 25.5 kg, 40 pack": what is left to send of a toDispatch() row */
    public static function leftText(array $r): string
    {
        $parts = [];
        foreach ($r['containers'] ?? ($r['crates'] > 0 ? ['Crate' => $r['crates']] : []) as $w => $n) {
            $parts[] = qty($n) . ' ' . strtolower(abs($n - 1) < self::EPS ? $w : Crates::containerPlural($w));
        }
        foreach ($r['loose'] as $u => $q) {
            $parts[] = qty($q) . ($u !== '' ? ' ' . $u : '');
        }
        return implode(', ', $parts);
    }
}
