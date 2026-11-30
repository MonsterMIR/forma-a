<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\ActivityLogger;
use App\Core\Database;
use App\Core\SessionManager;
use App\Models\User;

class AuthService
{
    private User $userModel;
    private \PDO $db;

    public function __construct()
    {
        $this->userModel = new User();
        $this->db        = Database::getInstance();
    }

    /**
     * ДОБАВЛЕНО (30.11.2026, раунд 215, по прямому указанию пользователя
     * перед началом промышленной эксплуатации -- "просто задержка (throttle),
     * без жёсткой блокировки"): защита от подбора пароля без полной
     * блокировки аккаунта. С каждой подряд неудачной попыткой входа для
     * одного и того же идентификатора (login, в нижнем регистре/без
     * пробелов -- даже если username не существует в users, чтобы не
     * давать разницу в поведении между "нет такого юзера" и "неверный
     * пароль") растёт обязательная пауза перед тем, как система вообще
     * начнёт проверять следующую попытку: 0с на 1-2 неудачах подряд (чтобы
     * не мешать обычной опечатке), дальше 2^(n-1) секунд, с потолком в 60с.
     * Это НЕ сон (sleep) внутри запроса (не держит воркер php-fpm) --
     * запрос, пришедший раньше положенного времени, сразу отклоняется с
     * понятным сообщением "подождите N секунд", пароль при этом даже не
     * проверяется. Успешный вход или истечение паузы сбрасывают счётчик.
     * Хранится в отдельной таблице login_throttle (создана раундом 215,
     * без миграций, напрямую CREATE TABLE -- см.
     * claude/analysis-2026-11-30-round215b-login-throttle.md), не в
     * users, чтобы не трогать схему основной таблицы пользователей.
     */
    private function throttleIdentifier(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    private function throttleCheck(string $identifier): ?int
    {
        // ВАЖНО: "прошло секунд" считаем через TIMESTAMPDIFF ВНУТРИ MySQL
        // (а не как PHP time() - strtotime(...)) -- на этом сервере
        // @@system_time_zone MySQL = '+05' (Ташкент), а PHP date.timezone =
        // 'UTC' (обнаружено и проверено на тесте этого же раунда 215:
        // разница ровно ~5 часов = 18000с). Если бы сравнивали время через
        // PHP strtotime() от строки, которую вернул MySQL NOW(), получили
        // бы систематическую ошибку на ~5 часов. Через TIMESTAMPDIFF прямо
        // в SQL обе стороны сравнения берутся из одних и тех же часов MySQL
        // -- расхождение часовых поясов роли не играет вообще.
        $stmt = $this->db->prepare(
            'SELECT failed_count, TIMESTAMPDIFF(SECOND, last_attempt_at, NOW()) AS elapsed
             FROM login_throttle WHERE identifier = ? LIMIT 1'
        );
        $stmt->execute([$identifier]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row || (int)$row['failed_count'] < 2) {
            return null; // 0-1 неудач подряд -- без паузы
        }

        $requiredDelay = min(60, (int)(2 ** ((int)$row['failed_count'] - 1)));
        $remaining     = $requiredDelay - (int)$row['elapsed'];

        return $remaining > 0 ? $remaining : null;
    }

    private function throttleRecordFailure(string $identifier): void
    {
        $this->db->prepare(
            'INSERT INTO login_throttle (identifier, failed_count, last_attempt_at)
             VALUES (?, 1, NOW())
             ON DUPLICATE KEY UPDATE failed_count = failed_count + 1, last_attempt_at = NOW()'
        )->execute([$identifier]);
    }

    private function throttleReset(string $identifier): void
    {
        $this->db->prepare('DELETE FROM login_throttle WHERE identifier = ?')->execute([$identifier]);
    }

    public function attempt(string $username, string $password, string $ip, string $userAgent): array
    {
        $throttleId = $this->throttleIdentifier($username);
        $wait       = $this->throttleCheck($throttleId);
        if ($wait !== null) {
            ActivityLogger::log(
                'auth', null, 'login', 'failure',
                "Login throttled: too many recent failed attempts for '{$username}', {$wait}s remaining"
            );
            return [
                'success' => false,
                'error'   => "Слишком много неудачных попыток входа. Подождите {$wait} сек. и попробуйте снова.",
            ];
        }

        $user = $this->userModel->findByUsername($username);

        if (!$user) {
            $this->throttleRecordFailure($throttleId);
            ActivityLogger::log(
                'auth', null, 'login', 'failure',
                "Login failed: user '{$username}' not found"
            );
            return ['success' => false, 'error' => 'Invalid username or password.'];
        }

        if (!$user['is_active']) {
            ActivityLogger::log(
                'auth', (int)$user['id'], 'login', 'failure',
                "Login failed: user '{$username}' is inactive"
            );
            return ['success' => false, 'error' => 'Your account is inactive. Contact administrator.'];
        }

        if (!password_verify($password, $user['password_hash'])) {
            $this->throttleRecordFailure($throttleId);
            ActivityLogger::log(
                'auth', (int)$user['id'], 'login', 'failure',
                "Login failed: wrong password for '{$username}'"
            );
            return ['success' => false, 'error' => 'Invalid username or password.'];
        }

        $this->throttleReset($throttleId);

        // Create DB session
        $session = SessionManager::createDbSession((int)$user['id'], $ip, $userAgent);

        // Update last login
        $this->userModel->updateLastLogin((int)$user['id']);

        // Set PHP auth
        Auth::login($user, $session['token'], $session['id']);

        ActivityLogger::log(
            'auth', (int)$user['id'], 'login', 'success',
            "User '{$username}' logged in successfully"
        );

        return ['success' => true, 'user' => $user];
    }

    public function logout(string $reason = 'logout'): void
    {
        $user      = Auth::user();
        $sessionId = Auth::sessionDbId();

        if ($sessionId) {
            SessionManager::closeDbSession($sessionId, $reason);
        }

        if ($user) {
            ActivityLogger::log(
                'auth', (int)$user['id'], 'logout', 'success',
                "User '{$user['username']}' logged out"
            );
        }

        Auth::logout();
        session_destroy();
    }
}