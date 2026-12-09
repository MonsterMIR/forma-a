<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * ДОБАВЛЕНО (09.12.2026, раунд 230, по прямому указанию пользователя):
 * "директору замутим персональную страницу где будут в виде дашборда
 * подробная инфа по системе на счет рейсов, актов, и так далее, и пусть на
 * этой странице будет вот такая вот интерактивная карта перрона аэропорта
 * где будут отражены заняты или нет те или иные стоянки и какими бортами
 * они заняты."
 *
 * Только чтение. Собирает всё для /director одним массивом (он же отдаётся
 * как JSON на /director/state для автообновления страницы).
 *
 * Занятость стоянок НЕ считается здесь заново — берётся из единственного
 * источника истины ParkingStandService::getStatusBoard() (физическая
 * занятость по установке колодок, раунд 174). Здесь только обогащение
 * (рейс прилёта/вылета ротации, аэропорты, плановое время вылета) и
 * отдельный список "запланировано" (МС№ назначен, колодок ещё нет) —
 * та же граница, что и в раунде 174: планирование не занимает стоянку.
 */
class DirectorDashboardService
{
    private \PDO $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function build(): array
    {
        $today = date('Y-m-d');

        return [
            'generated_at' => date('c'),
            'today'        => $today,
            'kpi'          => $this->kpis($today),
            'stands'       => $this->stands($today),
            'daily'        => $this->dailyFlights($today),
            'revenue'      => $this->monthlyRevenue(),
            'airlines'     => $this->topAirlines($today),
            'upcoming'     => $this->upcomingFlights($today),
            'recent_acts'  => $this->recentActs(),
        ];
    }

    /**
     * Раунд 231: урезанный набор для /tablo (ЦОК) — только стоянки, без
     * KPI/выручки/актов.
     */
    public function buildTablo(): array
    {
        $today = date('Y-m-d');
        return [
            'generated_at' => date('c'),
            'today'        => $today,
            'stands'       => $this->stands($today),
        ];
    }

    // ─── helpers ─────────────────────────────────────────────
    private function one(string $sql, array $p = []): mixed
    {
        $s = $this->db->prepare($sql);
        $s->execute($p);
        return $s->fetchColumn();
    }

    private function all(string $sql, array $p = []): array
    {
        $s = $this->db->prepare($sql);
        $s->execute($p);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ─── KPI ────────────────────────────────────────────────
    private function kpis(string $today): array
    {
        $monthStart = date('Y-m-01');
        $prevStart  = date('Y-m-01', strtotime('first day of last month'));
        $prevSame   = date('Y-m-d', strtotime('-1 month'));

        $flightsDay = $this->all(
            "SELECT operation_type, COUNT(*) n,
                    SUM(CASE WHEN operation_type='arrival' THEN COALESCE(pax_arrival,0)
                             ELSE COALESCE(pax_departure,0) END) pax
             FROM flights WHERE status='active' AND flight_date=? GROUP BY operation_type",
            [$today]
        );
        $arr = $dep = $paxDay = 0;
        foreach ($flightsDay as $r) {
            if ($r['operation_type'] === 'arrival') { $arr = (int)$r['n']; } else { $dep = (int)$r['n']; }
            $paxDay += (int)$r['pax'];
        }

        $monthFlights = (int)$this->one(
            "SELECT COUNT(*) FROM flights WHERE status='active' AND flight_date BETWEEN ? AND ?",
            [$monthStart, $today]
        );
        $prevFlights = (int)$this->one(
            "SELECT COUNT(*) FROM flights WHERE status='active' AND flight_date BETWEEN ? AND ?",
            [$prevStart, $prevSame]
        );
        $monthPax = (int)$this->one(
            "SELECT COALESCE(SUM(CASE WHEN operation_type='arrival' THEN COALESCE(pax_arrival,0)
                                      ELSE COALESCE(pax_departure,0) END),0)
             FROM flights WHERE status='active' AND flight_date BETWEEN ? AND ?",
            [$monthStart, $today]
        );
        $cancelledMonth = (int)$this->one(
            "SELECT COUNT(*) FROM flights WHERE status='cancelled' AND flight_date BETWEEN ? AND ?",
            [$monthStart, $today]
        );

        $acts = [];
        foreach ($this->all(
            "SELECT status, COUNT(*) n FROM acts WHERE act_date BETWEEN ? AND ? GROUP BY status",
            [$monthStart, $today]
        ) as $r) {
            $acts[$r['status']] = (int)$r['n'];
        }
        $draftsAll = (int)$this->one("SELECT COUNT(*) FROM acts WHERE status='draft'");

        $rev = ['USD' => 0.0, 'UZS' => 0.0];
        foreach ($this->all(
            "SELECT c.code cur, SUM(a.total_amount_with_vat) s
             FROM acts a JOIN currencies c ON c.id=a.settlement_currency_id
             WHERE a.status IN ('approved','exported') AND a.act_date BETWEEN ? AND ?
             GROUP BY c.code",
            [$monthStart, $today]
        ) as $r) {
            $rev[$r['cur']] = (float)$r['s'];
        }

        // Рейсы с прошедшей датой (текущий месяц, до вчера включительно), по
        // которым акт так и не сформирован (или все акты аннулированы).
        $noAct = (int)$this->one(
            "SELECT COUNT(*) FROM flights f
             WHERE f.status='active' AND f.flight_date BETWEEN ? AND ?
               AND NOT EXISTS (SELECT 1 FROM acts a WHERE a.flight_id=f.id AND a.status<>'cancelled')",
            [$monthStart, date('Y-m-d', strtotime('-1 day'))]
        );

        return [
            'flights_today'    => $arr + $dep,
            'arrivals_today'   => $arr,
            'departures_today' => $dep,
            'pax_today'        => $paxDay,
            'flights_month'    => $monthFlights,
            'flights_prev_same'=> $prevFlights,
            'pax_month'        => $monthPax,
            'cancelled_month'  => $cancelledMonth,
            'acts_month'       => [
                'draft'     => $acts['draft'] ?? 0,
                'approved'  => $acts['approved'] ?? 0,
                'exported'  => $acts['exported'] ?? 0,
                'cancelled' => $acts['cancelled'] ?? 0,
            ],
            'drafts_all'       => $draftsAll,
            'revenue_month'    => $rev,
            'flights_no_act'   => $noAct,
            'month_label'      => $this->monthName((int)date('n')) . ' ' . date('Y'),
        ];
    }

    // ─── Стоянки ─────────────────────────────────────────────
    private function stands(string $today): array
    {
        $board = (new ParkingStandService())->getStatusBoard();

        $flightCache = [];
        $loadFlight = function (?int $id) use (&$flightCache): ?array {
            if (!$id) { return null; }
            if (!array_key_exists($id, $flightCache)) {
                $rows = $this->all(
                    "SELECT f.id, f.operation_type, f.flight_number, f.flight_date, f.scheduled_time,
                            f.arr_date, f.arr_time, f.aircraft_type, f.aircraft_registration, f.route_type,
                            f.linked_flight_id, f.mc_number, f.flight_purpose,
                            al.name airline_name, al.iata_code airline_iata, al.icao_code airline_icao,
                            ao.iata_code orig_iata, ao.city orig_city, ad.iata_code dest_iata, ad.city dest_city
                     FROM flights f
                     LEFT JOIN airlines al ON al.id=f.airline_id
                     LEFT JOIN airports ao ON ao.id=f.origin_airport_id
                     LEFT JOIN airports ad ON ad.id=f.destination_airport_id
                     WHERE f.id=?",
                    [$id]
                );
                $flightCache[$id] = $rows[0] ?? null;
            }
            return $flightCache[$id];
        };

        $out = [];
        foreach ($board as $row) {
            $st   = $row['stand'];
            $item = [
                'code'       => (string)$st['code'],
                'pair_group' => $st['pair_group'] ?? null,
                'is_wide'    => (int)($st['is_wide'] ?? 0) === 1,
                'status'     => $row['occupied'] ? 'occupied' : 'free',
                'via'        => $row['occupied_via'] ?? null,
                'since'      => $row['occupied_since'] ?? null,
                'aircraft'   => null,
                'planned'    => [],
            ];
            if ($row['occupied'] && !empty($row['flight'])) {
                $occ = $loadFlight((int)$row['flight']['id']);
                $arrF = $depF = null;
                if ($occ) {
                    if ($occ['operation_type'] === 'arrival') {
                        $arrF = $occ;
                        $l = $loadFlight((int)($occ['linked_flight_id'] ?? 0));
                        $depF = ($l && $l['operation_type'] === 'departure') ? $l : null;
                    } else {
                        $depF = $occ;
                        $l = $loadFlight((int)($occ['linked_flight_id'] ?? 0));
                        $arrF = ($l && $l['operation_type'] === 'arrival') ? $l : null;
                    }
                }
                $base = $arrF ?? $depF ?? $occ ?? [];
                $item['aircraft'] = [
                    'reg'        => $base['aircraft_registration'] ?? null,
                    'type'       => $base['aircraft_type'] ?? null,
                    'airline'    => $base['airline_name'] ?? null,
                    'route_type' => $base['route_type'] ?? null,
                    'kind'       => $this->isHeli((string)($base['aircraft_type'] ?? '')) ? 'heli' : 'plane',
                    'arr'        => $arrF ? $this->flightBrief($arrF) : null,
                    'dep'        => $depF ? $this->flightBrief($depF) : null,
                ];
            }
            $out[$item['code']] = $item;
        }

        // Запланировано: МС№ назначен, колодок ещё нет (раунд 174 — это не
        // занятость, только план). Прилёты вчера/сегодня/завтра.
        $planned = $this->all(
            "SELECT f.id, f.flight_number, f.flight_date, f.scheduled_time, f.aircraft_type,
                    f.aircraft_registration, f.mc_number, al.name airline_name,
                    ao.iata_code orig_iata, ao.city orig_city
             FROM flights f
             LEFT JOIN airlines al ON al.id=f.airline_id
             LEFT JOIN airports ao ON ao.id=f.origin_airport_id
             WHERE f.status='active' AND f.operation_type='arrival'
               AND f.mc_number IS NOT NULL AND f.mc_number<>''
               AND f.flight_date BETWEEN ? AND ?
               AND (f.chocks_on IS NULL OR f.chocks_on='')
               AND NOT EXISTS (
                   SELECT 1 FROM flight_service_orders o JOIN services s ON s.id=o.service_id
                   WHERE o.flight_id=f.id AND s.code='CHOCKS' AND o.started_at IS NOT NULL)
             ORDER BY f.flight_date, f.scheduled_time",
            [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('+1 day'))]
        );
        foreach ($planned as $p) {
            $code = strtoupper(trim((string)$p['mc_number']));
            if (!isset($out[$code])) { continue; }
            $out[$code]['planned'][] = [
                'flight'  => $p['flight_number'],
                'date'    => $p['flight_date'],
                'time'    => $p['scheduled_time'] ? substr((string)$p['scheduled_time'], 0, 5) : null,
                'reg'     => $p['aircraft_registration'],
                'type'    => $p['aircraft_type'],
                'airline' => $p['airline_name'],
                'from'    => $p['orig_iata'] ?: $p['orig_city'],
            ];
            if ($out[$code]['status'] === 'free') {
                $out[$code]['status'] = 'planned';
            }
        }

        return array_values($out);
    }

    private function flightBrief(array $f): array
    {
        return [
            'id'      => (int)$f['id'],
            'number'  => $f['flight_number'],
            'date'    => $f['flight_date'],
            'time'    => $f['scheduled_time'] ? substr((string)$f['scheduled_time'], 0, 5) : null,
            'from'    => $f['orig_iata'] ?: $f['orig_city'],
            'to'      => $f['dest_iata'] ?: $f['dest_city'],
            'purpose' => $f['flight_purpose'] ?? null,
        ];
    }

    private function isHeli(string $type): bool
    {
        $t = mb_strtoupper($type);
        foreach (['MI-', 'MI8', 'MI17', 'МИ-', 'AS350', 'EC1', 'EC2', 'H125', 'H130', 'H145', 'BELL', 'AW1', 'R44', 'KA-'] as $p) {
            if (str_contains($t, $p)) { return true; }
        }
        return false;
    }

    // ─── Графики ─────────────────────────────────────────────
    private function dailyFlights(string $today): array
    {
        $from = date('Y-m-d', strtotime('-29 days'));
        $to   = date('Y-m-d', strtotime('+7 days'));
        $rows = $this->all(
            "SELECT flight_date d, operation_type t, COUNT(*) n FROM flights
             WHERE status='active' AND flight_date BETWEEN ? AND ?
             GROUP BY flight_date, operation_type",
            [$from, $to]
        );
        $map = [];
        foreach ($rows as $r) { $map[$r['d']][$r['t']] = (int)$r['n']; }
        $out = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
            $d = date('Y-m-d', $t);
            $out[] = [
                'date'       => $d,
                'arrivals'   => $map[$d]['arrival'] ?? 0,
                'departures' => $map[$d]['departure'] ?? 0,
                'future'     => $d > $today,
            ];
        }
        return $out;
    }

    private function monthlyRevenue(): array
    {
        $from = date('Y-m-01', strtotime('first day of -5 months'));
        $rows = $this->all(
            "SELECT DATE_FORMAT(a.act_date,'%Y-%m') m, c.code cur, SUM(a.total_amount_with_vat) s, COUNT(*) n
             FROM acts a JOIN currencies c ON c.id=a.settlement_currency_id
             WHERE a.status IN ('approved','exported') AND a.act_date>=?
             GROUP BY m, c.code",
            [$from]
        );
        $map = [];
        foreach ($rows as $r) { $map[$r['m']][$r['cur']] = ['sum' => (float)$r['s'], 'n' => (int)$r['n']]; }
        $out = [];
        for ($i = 5; $i >= 0; $i--) {
            $t = strtotime("first day of -$i months");
            $m = date('Y-m', $t);
            $out[] = [
                'month' => $m,
                'label' => $this->monthName((int)date('n', $t), true),
                'USD'   => $map[$m]['USD']['sum'] ?? 0,
                'UZS'   => $map[$m]['UZS']['sum'] ?? 0,
                'acts'  => ($map[$m]['USD']['n'] ?? 0) + ($map[$m]['UZS']['n'] ?? 0),
            ];
        }
        return $out;
    }

    private function topAirlines(string $today): array
    {
        $monthStart = date('Y-m-01');
        $rows = $this->all(
            "SELECT al.id, al.name, COUNT(f.id) flights,
                    (SELECT COALESCE(SUM(a.total_amount_with_vat),0) FROM acts a
                       JOIN flights f2 ON f2.id=a.flight_id JOIN currencies c ON c.id=a.settlement_currency_id
                      WHERE f2.airline_id=al.id AND c.code='USD' AND a.status IN ('approved','exported')
                        AND a.act_date BETWEEN ? AND ?) usd,
                    (SELECT COALESCE(SUM(a.total_amount_with_vat),0) FROM acts a
                       JOIN flights f2 ON f2.id=a.flight_id JOIN currencies c ON c.id=a.settlement_currency_id
                      WHERE f2.airline_id=al.id AND c.code='UZS' AND a.status IN ('approved','exported')
                        AND a.act_date BETWEEN ? AND ?) uzs
             FROM flights f JOIN airlines al ON al.id=f.airline_id
             WHERE f.status='active' AND f.flight_date BETWEEN ? AND ?
             GROUP BY al.id, al.name
             ORDER BY flights DESC, al.name
             LIMIT 8",
            [$monthStart, $today, $monthStart, $today, $monthStart, $today]
        );
        return array_map(fn($r) => [
            'name'    => $r['name'],
            'flights' => (int)$r['flights'],
            'usd'     => (float)$r['usd'],
            'uzs'     => (float)$r['uzs'],
        ], $rows);
    }

    // ─── Списки ──────────────────────────────────────────────
    private function upcomingFlights(string $today): array
    {
        $rows = $this->all(
            "SELECT f.id, f.operation_type, f.flight_number, f.flight_date, f.scheduled_time,
                    f.aircraft_type, f.aircraft_registration, f.mc_number, f.route_type,
                    al.name airline_name,
                    ao.iata_code orig_iata, ao.city orig_city, ad.iata_code dest_iata, ad.city dest_city
             FROM flights f
             LEFT JOIN airlines al ON al.id=f.airline_id
             LEFT JOIN airports ao ON ao.id=f.origin_airport_id
             LEFT JOIN airports ad ON ad.id=f.destination_airport_id
             WHERE f.status='active'
               AND ( (f.flight_date=? AND (f.scheduled_time IS NULL OR f.scheduled_time>=?))
                     OR f.flight_date=? )
             ORDER BY f.flight_date, f.scheduled_time IS NULL, f.scheduled_time
             LIMIT 14",
            [$today, date('H:i:s', time() - 3600), date('Y-m-d', strtotime('+1 day'))]
        );
        return array_map(fn($r) => [
            'op'      => $r['operation_type'],
            'number'  => $r['flight_number'],
            'date'    => $r['flight_date'],
            'time'    => $r['scheduled_time'] ? substr((string)$r['scheduled_time'], 0, 5) : null,
            'type'    => $r['aircraft_type'],
            'reg'     => $r['aircraft_registration'],
            'stand'   => $r['mc_number'],
            'airline' => $r['airline_name'],
            'route'   => $r['operation_type'] === 'arrival'
                ? ($r['orig_iata'] ?: $r['orig_city'])
                : ($r['dest_iata'] ?: $r['dest_city']),
            'intl'    => $r['route_type'] === 'international',
        ], $rows);
    }

    private function recentActs(): array
    {
        $rows = $this->all(
            "SELECT a.act_number, a.status, a.operation_type, a.total_amount_with_vat s, a.approved_at,
                    c.code cur, f.flight_number, f.aircraft_registration, al.name airline_name
             FROM acts a
             JOIN flights f ON f.id=a.flight_id
             LEFT JOIN airlines al ON al.id=f.airline_id
             LEFT JOIN currencies c ON c.id=a.settlement_currency_id
             WHERE a.status IN ('approved','exported') AND a.approved_at IS NOT NULL
             ORDER BY a.approved_at DESC
             LIMIT 8"
        );
        return array_map(fn($r) => [
            'number'  => $r['act_number'],
            'op'      => $r['operation_type'],
            'sum'     => (float)$r['s'],
            'cur'     => $r['cur'],
            'at'      => $r['approved_at'],
            'flight'  => $r['flight_number'],
            'reg'     => $r['aircraft_registration'],
            'airline' => $r['airline_name'],
        ], $rows);
    }

    private function monthName(int $n, bool $short = false): string
    {
        $full  = [1 => 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];
        $shortN = [1 => 'янв', 'фев', 'мар', 'апр', 'май', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];
        return $short ? $shortN[$n] : $full[$n];
    }
}
