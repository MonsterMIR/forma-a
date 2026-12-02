<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\View;
use App\Models\Aircraft;
use App\Models\AircraftServiceLog;
use App\Models\Flight;
use App\Models\Service;

/**
 * ДОБАВЛЕНО (21.10.2026, раунд 108, по прямому указанию пользователя):
 * "справочник бортов" — READ-ONLY страница текущего статуса каждого борта
 * (на земле у нас / улетел), по данным последнего по факту движения из
 * `flights` (см. App\Models\Flight::getFleetStatusBoard()).
 *
 * Это первый, безопасный шаг пересмотра логики автосвязки рейсов, начатого
 * после случая P4VVIP (рейсы #84/#97, акт 0077, раунд 106) — сама логика
 * связки (Flight::findLinkCandidates()/FlightService::autoLinkFlight())
 * этим раундом ЕЩЁ НЕ меняется, страница ничего не записывает в БД.
 *
 * Доступ — та же роль-матрица, что и у /flights (Permissions::
 * 'flights.view'), т.к. это производный отчёт по тем же данным, которые
 * эти роли и так видят на странице рейсов; отдельное право не заводим.
 *
 * ИЗМЕНЕНО (22.10.2026, раунд 117, по прямому указанию пользователя):
 * страница стала не только read-only отчётом, но и админкой мастер-
 * справочника MTOW бортов (таблица `aircraft`, см. App\Models\Aircraft).
 * Повод и концепция подробно описаны в App\Models\Aircraft и
 * App\Services\FlightService (блоки "РАУНД 117") — вкратце: MTOW
 * физически принадлежит борту, а не рейсу, и теперь хранится один раз в
 * справочнике и подставляется автоматически при создании/редактировании
 * новых рейсов того же борта, вместо повторного ручного ввода диспетчером
 * ЦОК на каждом рейсе (что и порождало расхождения — 9 из 45 бортов на
 * момент раунда 117).
 *
 * Редактирование (confirm/save) и JSON lookup для форм рейсов — только
 * admin/cok (та же роль-матрица, что и у создания/редактирования самих
 * рейсов, см. FlightController::store()/update()) — просмотр (index)
 * остаётся доступен всей широкой роль-матрице, как и раньше.
 *
 * ДОБАВЛЕНО (24.10.2026, раунд 121, по прямому указанию пользователя):
 * попап "История борта" между колонками "Авиакомпания" и "Стоянка" —
 * полная история рейсов конкретного борта в нашем аэропорту (и прилёты,
 * и вылеты). Read-only отчёт (см. history()), доступ — та же широкая
 * роль-матрица, что и у index(), т.к. это просто детализация того же
 * справочника по одному борту, ничего не пишет в БД.
 *
 * ДОБАВЛЕНО (19.11.2026, раунд 190, по прямому указанию пользователя —
 * «анкета борта»): show() — единая карточка одного борта (рейсы+акты
 * вперемешку с промежуточными вне-рейсовыми услугами, см. App\Models\
 * Aircraft::getDossierTimeline()); addService()/cancelService() — запись
 * и отмена промежуточной услуги (App\Models\AircraftServiceLog). Доступ
 * на просмотр (show) — та же широкая роль-матрица, что и у index()/
 * history(); запись (addService) — admin+supervisor; отмена
 * (cancelService) — только admin (цок — только просмотр, по прямому
 * указанию пользователя). Доступна анкета ЛЮБОГО борта в справочнике, без
 * привязки к is_based — пользователь явно отклонил такое ограничение.
 * Цена/тариф в Фазе 1 сознательно не считается — см. докблок
 * AircraftServiceLog.
 */
class AircraftController extends Controller
{
    private Flight $flightModel;
    private Aircraft $aircraftModel;

    public function __construct(\App\Core\Request $req, \App\Core\Response $res)
    {
        parent::__construct($req, $res);
        $this->flightModel = new Flight();
        $this->aircraftModel = new Aircraft();
    }

    public function index(array $params = []): void
    {
        $this->requireRole(['admin', 'cok', 'sop', 'spo', 'sst', 'aero', 'spasop', 'commercial', 'finance', 'supervisor', 'gsm', 'medical', 'balance']);

        $this->render('aircraft/index', [
            'title'    => 'Справочник бортов',
            'items'    => $this->aircraftModel->getAllWithFleetStatus(),
            'canEdit'  => Auth::hasRole(['admin', 'cok']),
        ]);
    }

    /**
     * ДОБАВЛЕНО (06.11.2026, раунд 154, по прямому указанию пользователя):
     * включение/выключение признака «борт базируется в нашем аэропорту»
     * (App\Models\Aircraft::is_based) — см. докблок Aircraft::setBased()
     * и Flight::findChronologicalLinkCandidates(). Доступ — та же роль-
     * матрица, что и у save() (подтверждение MTOW): admin/cok.
     */
    public function setBased(array $params = []): void
    {
        $this->requireRole(['admin', 'cok']);

        $id           = (int)$this->request->input('id');
        $registration = trim((string)$this->request->input('registration', ''));
        $isBased      = (string)$this->request->input('is_based', '0') === '1';
        $note         = trim((string)$this->request->input('based_note', ''));

        if (!$id) {
            View::setFlash('error', 'Борт не найден.');
            $this->redirect('/aircraft-status');
            return;
        }

        $this->aircraftModel->setBased($id, $isBased, $note ?: null, (int)Auth::id());

        View::setFlash('success', $isBased
            ? 'Борт ' . ($registration ?: '') . ' отмечен как базирующийся в нашем аэропорту.'
            : 'Борт ' . ($registration ?: '') . ' снят с базирования в нашем аэропорту.');
        $this->redirect('/aircraft-status');
    }

    /**
     * ДОБАВЛЕНО (22.10.2026, раунд 117): подтверждение/правка MTOW борта
     * начальником ЦОК (или админом) — после утверждения спорного значения,
     * либо коррекция ошибочно подтверждённого. См. App\Models\Aircraft::confirm().
     */
    public function save(array $params = []): void
    {
        $this->requireRole(['admin', 'cok']);

        $id           = (int)$this->request->input('id');
        $registration = trim((string)$this->request->input('registration', ''));
        $aircraftType = trim((string)$this->request->input('aircraft_type', ''));
        $mtowRaw      = $this->request->input('mtow');
        $mtow         = ($mtowRaw !== null && $mtowRaw !== '' && is_numeric($mtowRaw)) ? (float)$mtowRaw : null;
        // ДОБАВЛЕНО (02.12.2026, раунд 223): размах крыльев — необязательное
        // поле той же формы, см. App\Models\Aircraft::confirm().
        $wingspanRaw  = $this->request->input('wingspan_m');
        $wingspanM    = ($wingspanRaw !== null && $wingspanRaw !== '' && is_numeric($wingspanRaw)) ? (float)$wingspanRaw : null;

        if (!$id || $mtow === null || $mtow <= 0) {
            View::setFlash('error', 'Проверьте введённые данные — MTOW должен быть указан и больше нуля.');
            $this->redirect('/aircraft-status');
            return;
        }

        $this->aircraftModel->confirm($id, $aircraftType ?: null, $mtow, (int)Auth::id(), $wingspanM);
        $msg = 'MTOW борта ' . ($registration ?: '') . ' подтверждён: ' . $mtow . ' т.';
        if ($wingspanM !== null) {
            $msg .= ' Размах крыльев: ' . $wingspanM . ' м.';
        }
        View::setFlash('success', $msg);
        $this->redirect('/aircraft-status');
    }

    /**
     * ДОБАВЛЕНО (22.10.2026, раунд 117): JSON-поиск борта по регистрации —
     * используется формами создания/редактирования рейса (flights/create.php,
     * flights/edit.php), чтобы подставить MTOW из справочника при вводе уже
     * известного (подтверждённого) борта. Ничего не пишет в БД.
     *
     * Ответ:
     *   found=false              — борт ещё не встречался (ни одной записи)
     *   found=true, resolved=true  — борт подтверждён, mtow/aircraft_type можно подставлять
     *   found=true, resolved=false — борт "спорный" (расхождение в истории,
     *                                 ждёт решения ЦОК) ЛИБО был вручную сброшен
     *                                 администратором — подставлять НЕЛЬЗЯ,
     *                                 обычный ручной ввод
     */
    public function lookup(array $params = []): void
    {
        $this->requireRole(['admin', 'cok']);

        $registration = trim((string)$this->request->get('registration', ''));
        header('Content-Type: application/json');

        if ($registration === '') {
            echo json_encode(['found' => false]);
            return;
        }

        $row = $this->aircraftModel->findByRegistration($registration);
        if (!$row) {
            echo json_encode(['found' => false]);
            return;
        }

        if ($row['mtow'] !== null) {
            echo json_encode([
                'found'         => true,
                'resolved'      => true,
                'mtow'          => (float)$row['mtow'],
                'aircraft_type' => $row['aircraft_type'],
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        echo json_encode([
            'found'    => true,
            'resolved' => false,
        ]);
    }

    /**
     * ДОБАВЛЕНО (24.10.2026, раунд 121, по прямому указанию пользователя):
     * "добавь между Авиакомпания и Стоянка кнопку, которая в свою очередь
     * покажет в попап окне историю борта в нашем аэропорту" — JSON с
     * готовым HTML (та же схема, что и ActController::textBreakdown() /
     * ActService::buildBreakdownHtml() — попап списка актов, round71b/80):
     * все рейсы этого борта (и прилёты, и вылеты) в нашем аэропорту, новые
     * сверху. Read-only, ничего не пишет в БД. См. App\Models\Flight::
     * getHistoryByRegistration().
     */
    public function history(array $params = []): void
    {
        $this->requireRole(['admin', 'cok', 'sop', 'spo', 'sst', 'aero', 'spasop', 'commercial', 'finance', 'supervisor', 'gsm', 'medical', 'balance']);

        $registration = trim((string)$this->request->get('registration', ''));
        header('Content-Type: application/json');

        if ($registration === '') {
            echo json_encode(['success' => false, 'message' => 'Не указана регистрация борта.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $rows = $this->flightModel->getHistoryByRegistration($registration);
        echo json_encode([
            'success'      => true,
            'registration' => $registration,
            'count'        => count($rows),
            'html'         => $this->renderHistoryHtml($rows),
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * ДОБАВЛЕНО (19.11.2026, раунд 190, по прямому указанию пользователя
     * — «анкета борта»): единая карточка одного борта. Доступ — та же
     * широкая роль-матрица, что и у index()/history() (просто ещё один
     * производный отчёт по тем же данным + промежуточные услуги).
     */
    public function show(array $params = []): void
    {
        $this->requireRole(['admin', 'cok', 'sop', 'spo', 'sst', 'aero', 'spasop', 'commercial', 'finance', 'supervisor', 'gsm', 'medical', 'balance']);

        $id = (int)($params['id'] ?? 0);
        $aircraft = $this->aircraftModel->find($id);
        if (!$aircraft) {
            View::setFlash('error', 'Борт не найден.');
            $this->redirect('/aircraft-status');
            return;
        }

        $timeline  = $this->aircraftModel->getDossierTimeline($aircraft);
        // ИЗМЕНЕНО (19.11.2026, раунд 191): не тарифицируемые услуги
        // (services.is_non_billable=1, напр. CHOCKS — промежуточные
        // снятия/установки колодок) никогда не сводятся в акт (см.
        // AircraftServiceLog::getDraftsByAircraft()) и остаются в статусе
        // draft НАВСЕГДА по дизайну — это их ожидаемое конечное
        // состояние, а не "зависшая" запись, поэтому не считаем их в
        // счётчике "не сведено в акт" (иначе баннер был бы вечно активен
        // и вводил бы в заблуждение).
        $draftCount = count(array_filter(
            $timeline,
            static fn(array $e) => $e['type'] === 'service'
                && $e['data']['status'] === 'draft'
                && empty($e['data']['service_is_non_billable'])
        ));

        $this->render('aircraft/show', [
            'title'      => 'Анкета борта ' . $aircraft['registration'],
            'aircraft'   => $aircraft,
            'timeline'   => $timeline,
            'draftCount' => $draftCount,
            'canLog'     => Auth::hasRole(['admin', 'supervisor']),
            'canCancel'  => Auth::hasRole(['admin']),
            'services'   => (new Service())->getAllActive(),
        ]);
    }

    /**
     * ДОБАВЛЕНО (19.11.2026, раунд 190, по прямому указанию пользователя):
     * запись промежуточной (вне-рейсовой) услуги в анкету борта. Роль —
     * admin + supervisor (ЦОК по прямому указанию пользователя — только
     * просмотр: "коммерсам это безнадобности, админ да полный доступ, цок
     * смотритель, а супервайзер он вводит все эти данные"). БЕЗ
     * цены/тарифа — см. докблок App\Models\AircraftServiceLog.
     */
    public function addService(array $params = []): void
    {
        $this->requireRole(['admin', 'supervisor']);

        $id = (int)($params['id'] ?? 0);
        $aircraft = $this->aircraftModel->find($id);
        if (!$aircraft) {
            View::setFlash('error', 'Борт не найден.');
            $this->redirect('/aircraft-status');
            return;
        }

        $serviceId  = (int)$this->request->input('service_id');
        $quantity   = (float)$this->request->input('quantity', 1);
        $renderedAtRaw = trim((string)$this->request->input('rendered_at', ''));
        $notes      = trim((string)$this->request->input('notes', ''));

        $renderedAt = null;
        if ($renderedAtRaw !== '') {
            $ts = strtotime($renderedAtRaw);
            if ($ts !== false) {
                $renderedAt = date('Y-m-d H:i:s', $ts);
            }
        }

        if (!$serviceId || $quantity <= 0 || $renderedAt === null) {
            View::setFlash('error', 'Заполните услугу, количество и дату/время оказания.');
            $this->redirect('/aircraft-status/' . $id);
            return;
        }

        $logId = (new AircraftServiceLog())->createDraft($id, $serviceId, $renderedAt, $quantity, $notes ?: null, (int)Auth::id());

        \App\Core\ActivityLogger::log(
            'aircraft_service_log', $logId, 'aircraft_service_log_add', 'success',
            "Записана промежуточная услуга (вне рейса) борту {$aircraft['registration']}: service_id={$serviceId}, qty={$quantity}, rendered_at={$renderedAt}",
            null,
            ['aircraft_id' => $id, 'service_id' => $serviceId, 'quantity' => $quantity, 'rendered_at' => $renderedAt]
        );

        View::setFlash('success', 'Услуга записана в анкету борта ' . $aircraft['registration'] . '.');
        $this->redirect('/aircraft-status/' . $id);
    }

    /**
     * ДОБАВЛЕНО (19.11.2026, раунд 190, по прямому указанию пользователя):
     * отмена ошибочно внесённой промежуточной услуги — ТОЛЬКО admin, и
     * ТОЛЬКО пока запись в статусе draft (см. AircraftServiceLog::cancel()).
     */
    public function cancelService(array $params = []): void
    {
        $this->requireRole(['admin']);

        $id    = (int)($params['id'] ?? 0);
        $logId = (int)($params['logId'] ?? 0);

        $ok = (new AircraftServiceLog())->cancel($logId, (int)Auth::id());

        if ($ok) {
            \App\Core\ActivityLogger::log('aircraft_service_log', $logId, 'aircraft_service_log_cancel', 'success', "Отменена промежуточная запись №{$logId}", null, null);
            View::setFlash('success', 'Запись отменена.');
        } else {
            View::setFlash('error', 'Запись не найдена или уже не черновик.');
        }
        $this->redirect('/aircraft-status/' . $id);
    }

    /**
     * ДОБАВЛЕНО (24.10.2026, раунд 121) — см. history() выше. Разметка и
     * статус-бейджи акта намеренно зеркалят resources/views/flights/index.php
     * (та же палитра/подписи статусов акта), чтобы попап визуально не
     * расходился с тем, что пользователь уже видит на странице /flights.
     */
    private function renderHistoryHtml(array $rows): string
    {
        if (empty($rows)) {
            return '<div class="text-muted text-center py-3">Рейсов этого борта в системе не найдено.</div>';
        }

        $actBadgeClass = static function (?string $status): string {
            return match ($status) {
                'draft'     => 'bg-warning text-dark',
                'approved'  => 'bg-success',
                'exported'  => 'bg-primary',
                'cancelled' => 'bg-danger',
                default     => 'bg-secondary',
            };
        };
        $actStatusLabel = static function (?string $status): string {
            return match ($status) {
                'draft'     => 'Предв.',
                'approved'  => 'Утверждён',
                'exported'  => 'Экспорт.',
                'cancelled' => 'Отменён',
                default     => e((string)$status),
            };
        };

        ob_start();
        ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Рейс</th>
                        <th>Дата/время</th>
                        <th>Тип</th>
                        <th>Откуда</th>
                        <th>Куда</th>
                        <th>Стоянка</th>
                        <th>Связан</th>
                        <th>Акт</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $f): ?>
                    <tr>
                        <td><a href="/flights/<?= (int)$f['id'] ?>" target="_blank"><?= e($f['flight_number']) ?></a></td>
                        <td>
                            <?= e($f['flight_date']) ?>
                            <?php if (!empty($f['scheduled_time'])): ?> <?= e(substr((string)$f['scheduled_time'], 0, 5)) ?><?php endif; ?>
                        </td>
                        <td>
                            <?= $f['operation_type'] === 'arrival'
                                ? '<span class="badge bg-success">прилёт</span>'
                                : '<span class="badge bg-warning text-dark">вылет</span>' ?>
                        </td>
                        <td><?= e($f['origin_iata'] ?? $f['origin_name'] ?? '—') ?></td>
                        <td><?= e($f['destination_iata'] ?? $f['destination_name'] ?? '—') ?></td>
                        <td><?= e($f['mc_number'] ?? '—') ?></td>
                        <td>
                            <?= !empty($f['linked_flight_id'])
                                ? '<span class="badge bg-info text-dark">да</span>'
                                : '<span class="badge bg-light text-muted border">нет</span>' ?>
                        </td>
                        <td>
                            <?php if (empty($f['act_id'])): ?>
                                <span class="badge bg-secondary">нет акта</span>
                            <?php else: ?>
                                <a href="/acts/<?= (int)$f['act_id'] ?>" target="_blank" class="badge text-decoration-none <?= $actBadgeClass($f['act_status']) ?>">
                                    <?= $actStatusLabel($f['act_status']) ?>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}
