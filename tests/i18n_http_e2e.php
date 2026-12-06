<?php
declare(strict_types=1);

/**
 * HTTP end-to-end coverage for persisted language preferences.
 *
 * Included from integration.php after its disposable user and two-tenant
 * fixtures have been created. Starts a local PHP server against that same
 * isolated test database and exercises real login/session/HTTP requests.
 */
$runProcuraI18nHttpE2E = static function (
    PDO $db,
    callable $assert,
    string $userId,
    string $email,
    string $password,
    string $membershipA,
    string $membershipB,
    string $organizationA,
    string $organizationB
): void {
    $original = $db->prepare(
        'SELECT language_preference FROM users WHERE id = :id'
    );
    $original->execute(['id' => $userId]);
    $originalUserLocale = $original->fetchColumn();

    $organizationLocales = $db->prepare(
        'SELECT id, default_language FROM organizations WHERE id IN (:a, :b)'
    );
    $organizationLocales->execute(['a' => $organizationA, 'b' => $organizationB]);
    $originalOrganizationLocales = [];
    foreach ($organizationLocales->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $originalOrganizationLocales[(string) $row['id']] = $row['default_language'];
    }

    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a port for language HTTP end-to-end checks: ' . $error);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    if (!is_string($address) || !preg_match('/:(\\d+)$/', $address, $portMatch)) {
        throw new RuntimeException('Cannot determine the language HTTP test port.');
    }
    $baseUrl = 'http://' . $address;
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-S', $address, '-t', PROCURA_ROOT . '/public', PROCURA_ROOT . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        PROCURA_ROOT
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the local HTTP server for language tests.');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $request = static function (string $method, string $path, array $data = [], ?string &$cookie = null) use ($baseUrl): array {
        $headers = ['Connection: close'];
        if ($cookie !== null && $cookie !== '') {
            $headers[] = 'Cookie: ' . $cookie;
        }
        $options = [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 5,
        ];
        if ($method === 'POST') {
            $options['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
            $options['content'] = http_build_query($data);
        }
        $context = stream_context_create(['http' => $options]);
        $body = @file_get_contents($baseUrl . $path, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        $location = null;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\\/\\S+\\s+(\\d+)/', $header, $match)) {
                $status = (int) $match[1];
            } elseif (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, strlen('Location:')));
            } elseif (preg_match('/^Set-Cookie:\\s*PROCURA_SESSION=([^;]+)/i', $header, $match)) {
                $cookie = 'PROCURA_SESSION=' . $match[1];
            }
        }
        return ['status' => $status, 'location' => $location, 'body' => is_string($body) ? $body : ''];
    };

    $csrfFrom = static function (string $html): string {
        if (!preg_match('/name="_csrf"\\s+value="([^"]+)"/', $html, $match)) {
            throw new RuntimeException('CSRF token was not present in an HTTP end-to-end response.');
        }
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };

    $loginAndSelect = static function (string $membershipId) use ($request, $csrfFrom, $email, $password): array {
        $cookie = null;
        $login = $request('GET', '/login', [], $cookie);
        if ($login['status'] !== 200) {
            throw new RuntimeException('Language E2E login page did not return HTTP 200.');
        }
        $submitted = $request('POST', '/login', [
            '_csrf' => $csrfFrom($login['body']),
            'email' => $email,
            'password' => $password,
        ], $cookie);
        if ($submitted['status'] !== 303 || $submitted['location'] !== '/select-organization') {
            throw new RuntimeException('Language E2E login did not reach organization selection: HTTP ' . $submitted['status'] . ', location=' . (string) $submitted['location'] . ', body=' . substr(strip_tags($submitted['body']), 0, 240) . ', server=' . substr((string) stream_get_contents($pipes[2]), 0, 1200));
        }
        $selection = $request('GET', '/select-organization', [], $cookie);
        if ($selection['status'] !== 200 || !str_contains($selection['body'], $membershipId)) {
            throw new RuntimeException('Language E2E organization selection did not contain the fixture membership.');
        }
        $selected = $request('POST', '/select-organization', [
            '_csrf' => $csrfFrom($selection['body']),
            'membership_id' => $membershipId,
        ], $cookie);
        if ($selected['status'] !== 303 || $selected['location'] !== '/app') {
            throw new RuntimeException('Language E2E organization selection did not reach the dashboard.');
        }
        return [$cookie, $request];
    };

    try {
        $db->prepare('UPDATE organizations SET default_language = :locale WHERE id = :id')
            ->execute(['locale' => 'en', 'id' => $organizationA]);
        $db->prepare('UPDATE organizations SET default_language = :locale WHERE id = :id')
            ->execute(['locale' => 'sr', 'id' => $organizationB]);
        $db->prepare('UPDATE users SET language_preference = NULL WHERE id = :id')
            ->execute(['id' => $userId]);

        $ready = false;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $health = $request('GET', '/health');
            if ($health['status'] === 200 && str_contains($health['body'], '"status":"ok"')) {
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if (!$ready) {
            throw new RuntimeException('Language HTTP end-to-end server did not become ready.');
        }

        [$cookieA] = $loginAndSelect($membershipA);
        $dashboardA = $request('GET', '/app', [], $cookieA);
        $assert('i18n_http_organization_default_en_is_applied', $dashboardA['status'] === 200
            && str_contains($dashboardA['body'], 'Dashboard')
            && !str_contains($dashboardA['body'], 'Kontrolna tabla'));

        $setSerbian = $request('POST', '/settings/language', [
            '_csrf' => $csrfFrom($dashboardA['body']),
            'language_preference' => 'sr',
        ], $cookieA);
        $dashboardUserSr = $request('GET', '/app', [], $cookieA);
        $assert('i18n_http_user_preference_overrides_organization', $setSerbian['status'] === 303
            && $dashboardUserSr['status'] === 200
            && str_contains($dashboardUserSr['body'], 'Kontrolna tabla'));

        $db->prepare('UPDATE users SET language_preference = NULL WHERE id = :id')
            ->execute(['id' => $userId]);
        [$cookieB] = $loginAndSelect($membershipB);
        $dashboardB = $request('GET', '/app', [], $cookieB);
        $assert('i18n_http_second_organization_uses_its_own_default', $dashboardB['status'] === 200
            && str_contains($dashboardB['body'], 'Kontrolna tabla'));

        $setEnglish = $request('POST', '/settings/language', [
            '_csrf' => $csrfFrom($dashboardB['body']),
            'language_preference' => 'en',
        ], $cookieB);
        $dashboardUserEn = $request('GET', '/app', [], $cookieB);
        $assert('i18n_http_user_preference_overrides_serbian_organization', $setEnglish['status'] === 303
            && $dashboardUserEn['status'] === 200
            && str_contains($dashboardUserEn['body'], 'Dashboard'));

        $ajax = $request('GET', '/api/requisition-products?q=te', [], $cookieB);
        $ajaxJson = json_decode($ajax['body'], true);
        $assert('i18n_http_ajax_forbidden_response_uses_user_locale', $ajax['status'] === 403
            && is_array($ajaxJson)
            && ($ajaxJson['code'] ?? null) === 'common.error.forbidden'
            && ($ajaxJson['error'] ?? null) === 'You are not allowed to perform this action.');

        $cookieC = null;
        $loginC = $request('GET', '/login', [], $cookieC);
        $postC = $request('POST', '/login', [
            '_csrf' => $csrfFrom($loginC['body']),
            'email' => $email,
            'password' => $password,
        ], $cookieC);
        $selectionC = $request('GET', '/select-organization', [], $cookieC);
        $request('POST', '/select-organization', [
            '_csrf' => $csrfFrom($selectionC['body']),
            'membership_id' => $membershipB,
        ], $cookieC);
        $dashboardPersisted = $request('GET', '/app', [], $cookieC);
        $assert('i18n_http_user_preference_persists_across_new_session', $postC['status'] === 303
            && $dashboardPersisted['status'] === 200
            && str_contains($dashboardPersisted['body'], 'Dashboard'));

        $anonymousAjax = $request('GET', '/api/requisition-products?q=te');
        $anonymousJson = json_decode($anonymousAjax['body'], true);
        $assert('i18n_http_unauthenticated_ajax_returns_safe_json', $anonymousAjax['status'] === 401
            && is_array($anonymousJson)
            && ($anonymousJson['code'] ?? null) === 'common.error.unauthenticated'
            && is_string($anonymousJson['error'] ?? null)
            && $anonymousJson['error'] === 'Prijavite se da biste nastavili.');
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) { fclose($pipe); }
            }
            proc_close($process);
        }
        $db->prepare('UPDATE users SET language_preference = :locale WHERE id = :id')
            ->execute(['locale' => $originalUserLocale === false ? null : $originalUserLocale, 'id' => $userId]);
        foreach ($originalOrganizationLocales as $organizationId => $locale) {
            $db->prepare('UPDATE organizations SET default_language = :locale WHERE id = :id')
                ->execute(['locale' => $locale, 'id' => $organizationId]);
        }
    }
};

$runProcuraI18nHttpE2E(
    $db,
    $assert,
    $userId,
    $email,
    $password,
    $membershipA,
    $membershipB,
    $organizationA,
    $organizationB
);
