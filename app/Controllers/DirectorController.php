<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Permissions;
use App\Services\DirectorDashboardService;

/**
 * ДОБАВЛЕНО (09.12.2026, раунд 230): персональная панель директора —
 * дашборд по рейсам/актам/выручке + интерактивная карта перрона
 * (визуальный стиль взят из прототипа "HUMO-Stoyanki" сотрудников УИТ,
 * данные — только из Формы А, см. DirectorDashboardService).
 *
 * Только просмотр. Доступ: роль director (+ admin), право director.view.
 *   GET /director        — страница (первичные данные встроены в HTML)
 *   GET /director/state  — те же данные JSON, для автообновления раз в 30 с
 */
class DirectorController extends Controller
{
    private function guard(): void
    {
        if (!Auth::user()) {
            $this->redirect('/login');
            exit;
        }
        if (!Permissions::can('director.view')) {
            http_response_code(403);
            $this->render('errors/403');
            exit;
        }
    }

    public function index(array $params = []): void
    {
        $this->guard();
        $state = (new DirectorDashboardService())->build();

        $this->render('director/index', [
            'layout' => 'director',
            'title'  => 'Панель директора',
            'state'  => $state,
            'board'  => isset($_GET['tablo']),
        ]);
    }

    public function state(array $params = []): void
    {
        if (!Auth::user() || !Permissions::can('director.view')) {
            $this->json(['error' => 'unauthorized'], 401);
            return;
        }
        header('Cache-Control: no-store');
        $this->json((new DirectorDashboardService())->build());
    }
}
