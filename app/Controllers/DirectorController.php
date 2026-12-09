<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\ActivityLogger;
use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Core\SessionManager;
use App\Core\Permissions;
use App\Models\User;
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
            $this->render('errors/403', [], 403);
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

    /**
     * ДОБАВЛЕНО (09.12.2026, раунд 231): "у сотрудников ЦОК добавь вот эту
     * кнопку [Табло]. только эту кнопку и ее функции" — отдельная страница
     * /tablo: только карта перрона + "Сейчас на перроне", в режиме табло.
     * Отдельный маршрут и отдельный (урезанный) JSON — чтобы ЦОК не получал
     * выручку/KPI директора даже скрытыми в данных страницы.
     */
    public function tablo(array $params = []): void
    {
        if (!Auth::user()) { $this->redirect('/login'); exit; }
        if (!Permissions::can('tablo.view')) { http_response_code(403); $this->render('errors/403', [], 403); exit; }
        $this->render('director/tablo', [
            'layout'    => 'director',
            'title'     => 'Табло стоянок',
            'subtitle'  => 'Табло стоянок · Форма А',
            'state'     => (new DirectorDashboardService())->buildTablo(),
            'board'     => true,
            'tabloOnly' => true,
            'stateUrl'  => '/tablo/state',
        ]);
    }

    public function tabloState(array $params = []): void
    {
        if (!Auth::user() || !Permissions::can('tablo.view')) {
            $this->json(['error' => 'unauthorized'], 401);
            return;
        }
        header('Cache-Control: no-store');
        $this->json((new DirectorDashboardService())->buildTablo());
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

    // ─── Раунд 232: Android-приложение директора ─────────────
    /**
     * ДОБАВЛЕНО (09.12.2026, раунд 232, по просьбе пользователя: "интерфейс
     * директора ... в персональное приложение для андроид ... без логина и
     * пароля"). Вход приложения по ключу:
     *   GET /director/app  с заголовками X-Director-App-Key и X-Device-Id
     * Ключ — 256-битный, в БД хранится только SHA-256 (director_app_keys).
     * Привязка к устройству: первое устройство, вошедшее по ключу,
     * закрепляется (device_hash); с другого устройства тот же ключ не пустит.
     * Отзыв ключа: UPDATE director_app_keys SET revoked_at=NOW() WHERE id=…
     * Сессия создаётся штатно (SessionManager + Auth::login, как при обычном
     * входе) только для активного пользователя роли director, у которого
     * кроме /director (и /tablo) ничего нет.
     */
    public function appEntry(array $params = []): void
    {
        $key    = (string)($_SERVER['HTTP_X_DIRECTOR_APP_KEY'] ?? '');
        $device = (string)($_SERVER['HTTP_X_DEVICE_ID'] ?? '');

        if ($key === '' || $device === '') {
            $u = Auth::user();
            if ($u && ($u['role_code'] ?? '') === 'director') { $this->redirect('/director'); return; }
            $this->appDeny('Эта страница открывается только из приложения HUMO Директор.');
            return;
        }

        $db = Database::getInstance();
        $st = $db->prepare("SELECT * FROM director_app_keys WHERE key_hash = ? AND revoked_at IS NULL LIMIT 1");
        $st->execute([hash('sha256', $key)]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            ActivityLogger::log('auth', null, 'director_app', 'failure', 'Director app: unknown or revoked key');
            $this->appDeny('Ключ приложения недействителен или отозван. Обратитесь в УИТ.');
            return;
        }

        $devHash = hash('sha256', $device);
        if ($row['device_hash'] === null) {
            $up = $db->prepare("UPDATE director_app_keys SET device_hash = ?, device_bound_at = NOW() WHERE id = ? AND device_hash IS NULL");
            $up->execute([$devHash, $row['id']]);
            $row['device_hash'] = $devHash;
            ActivityLogger::log('auth', (int)$row['user_id'], 'director_app', 'success', "Director app key #{$row['id']} bound to device");
        } elseif (!hash_equals((string)$row['device_hash'], $devHash)) {
            ActivityLogger::log('auth', (int)$row['user_id'], 'director_app', 'failure', "Director app key #{$row['id']}: other device");
            $this->appDeny('Приложение привязано к другому телефону. Обратитесь в УИТ.');
            return;
        }

        $user = (new User())->findWithRole((int)$row['user_id']);
        if (!$user || !$user['is_active'] || ($user['role_code'] ?? '') !== 'director') {
            $this->appDeny('Учётная запись директора отключена. Обратитесь в УИТ.');
            return;
        }

        $session = SessionManager::createDbSession((int)$user['id'], $_SERVER['REMOTE_ADDR'] ?? '', 'HUMO Director app; ' . substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200));
        (new User())->updateLastLogin((int)$user['id']);
        Auth::login($user, $session['token'], $session['id']);
        $db->prepare("UPDATE director_app_keys SET last_used_at = NOW() WHERE id = ?")->execute([$row['id']]);
        ActivityLogger::log('auth', (int)$user['id'], 'login', 'success', "Director app login (key #{$row['id']})");

        $this->redirect('/director');
    }

    private function appDeny(string $msg): void
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>HUMO Директор</title></head><body style="margin:0;font-family:system-ui,Segoe UI,Arial;background:linear-gradient(120deg,#4f46e5,#7c3aed 45%,#db2777);min-height:100vh;display:grid;place-items:center;color:#fff">'
           . '<div style="max-width:420px;padding:28px;text-align:center"><div style="font-size:13px;letter-spacing:3px;opacity:.8">TOSHKENT · HUMO</div>'
           . '<div style="font-size:28px;font-weight:900;margin:4px 0 18px">HUMO AIRPORT</div>'
           . '<div style="background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.3);border-radius:14px;padding:18px;font-size:16px;line-height:1.5">'
           . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div></div></body></html>';
        exit;
    }

    /** Скачивание APK — только администратор (ключ внутри APK). */
    public function appDownload(array $params = []): void
    {
        $this->requireRole('admin');
        // НЕ внутри public_html: nginx этого сайта отдаёт статику по расширению
        // прямо из public_html (в т.ч. storage/), а в APK зашит ключ. (раунд 232)
        // ?variant=test — тестовая сборка со своим ключом (для проверки на планшете УИТ)
        $name = (($_GET['variant'] ?? '') === 'test') ? 'HUMO-Director-TEST.apk' : 'HUMO-Director.apk';
        $file = dirname(BASE_PATH) . '/private/director-app/' . $name;
        if (!is_file($file)) { http_response_code(404); echo 'APK ещё не собран'; exit; }
        $this->response->download($file, $name, 'application/vnd.android.package-archive');
    }
}
