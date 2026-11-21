<?php
declare(strict_types=1);

use Procura\Auth\AuthService;
use Procura\Auth\LoginThrottle;
use Procura\Core\Config;
use Procura\Core\Csrf;
use Procura\Core\Html;
use Procura\Core\Session;

require dirname(__DIR__) . '/app/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'self\'; style-src \'self\' \'unsafe-inline\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'self\'');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function redirectTo(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function renderPage(string $title, string $content): never
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="sr"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . Html::escape($title) . ' · PROCURA</title>';
    echo '<style>
        :root{font-family:system-ui,sans-serif;color:#17202a;background:#f3f5f7}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}
        main{width:min(460px,100%);background:#fff;border:1px solid #e1e5e9;border-radius:14px;padding:30px}
        h1{font-size:22px;letter-spacing:.06em;margin:0 0 6px}h2{font-size:19px;margin:24px 0 8px}
        p{color:#5b6672;line-height:1.5}.field{margin:16px 0}label{display:block;font-size:14px;font-weight:600;margin-bottom:6px}
        input,select{width:100%;padding:12px;border:1px solid #cbd2d9;border-radius:8px;font:inherit}
        button{width:100%;padding:12px;border:0;border-radius:8px;background:#17202a;color:white;font:inherit;font-weight:600;cursor:pointer}
        .error{padding:10px 12px;border-radius:8px;background:#fff1f0;color:#9f2525;font-size:14px}
        .muted{font-size:12px;color:#78838e;margin-top:20px}
    </style></head><body><main><h1>PROCURA</h1>' . $content . '</main></body></html>';
    exit;
}

if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'application' => 'PROCURA'], JSON_UNESCAPED_SLASHES);
    exit;
}

Session::start();

if ($path === '/login' && $method === 'GET') {
    if (isset($_SESSION['user_id'])) {
        $destination = isset($_SESSION['membership_id'], $_SESSION['organization_id'])
            ? '/app'
            : '/select-organization';
        redirectTo($destination);
    }
    $error = isset($_GET['error']) ? '<p class="error">Prijava nije uspela. Proverite podatke ili pokušajte kasnije.</p>' : '';
    renderPage('Prijava', $error . '
        <h2>Prijava</h2>
        <p>Pristup sistemu za upravljanje nabavkom.</p>
        <form method="post" action="/login">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="190" autocomplete="username" required></div>
            <div class="field"><label for="password">Lozinka</label><input id="password" name="password" type="password" maxlength="4096" autocomplete="current-password" required></div>
            <button type="submit">Prijavi se</button>
        </form><div class="muted">PROCURA · Be Well pilot</div>');
}

if ($path === '/login' && $method === 'POST') {
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage('Istekla forma', '<p class="error">Forma je istekla. Osvežite stranicu i pokušajte ponovo.</p><p><a href="/login">Nazad na prijavu</a></p>');
    }

    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $throttle = new LoginThrottle();

    if ($throttle->isBlocked($email, $ip)) {
        redirectTo('/login?error=1');
    }

    $result = (new AuthService())->authenticate($email, $password);
    $throttle->record($email, $ip, $result !== null);

    if ($result === null) {
        redirectTo('/login?error=1');
    }

    Session::regenerate();
    $_SESSION['user_id'] = $result['user']['id'];
    $_SESSION['user_name'] = $result['user']['full_name'];
    $_SESSION['memberships'] = $result['memberships'];
    Csrf::rotate();

    if (count($result['memberships']) === 1) {
        $_SESSION['membership_id'] = $result['memberships'][0]['membership_id'];
        $_SESSION['organization_id'] = $result['memberships'][0]['organization_id'];
        $_SESSION['organization_name'] = $result['memberships'][0]['organization_name'];
        redirectTo('/app');
    }

    redirectTo('/select-organization');
}

if ($path === '/select-organization' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) {
        redirectTo('/login');
    }

    // Refresh membership state so revoked access cannot remain selectable.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }
    $_SESSION['memberships'] = $memberships;

    $options = '';
    foreach ($memberships as $membership) {
        $id = Html::escape((string) $membership['membership_id']);
        $name = Html::escape((string) $membership['organization_name']);
        $options .= '<option value="' . $id . '">' . $name . '</option>';
    }

    renderPage('Izbor organizacije', '
        <h2>Izaberite organizaciju</h2>
        <p>Vaš nalog ima pristup više organizacija.</p>
        <form method="post" action="/select-organization">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <div class="field"><label for="membership">Organizacija</label><select id="membership" name="membership_id" required>' . $options . '</select></div>
            <button type="submit">Nastavi</button>
        </form>');
}

if ($path === '/select-organization' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        redirectTo('/login');
    }
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage('Istekla forma', '<p class="error">Forma je istekla. Osvežite stranicu.</p>');
    }

    // Never trust the membership list stored in the session for authorization.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }
    $_SESSION['memberships'] = $memberships;

    $selectedId = (string) ($_POST['membership_id'] ?? '');
    $selected = null;
    foreach ($memberships as $membership) {
        if (hash_equals((string) $membership['membership_id'], $selectedId)) {
            $selected = $membership;
            break;
        }
    }
    if ($selected === null) {
        http_response_code(403);
        renderPage('Nedozvoljen pristup', '<p class="error">Izabrana organizacija nije dostupna ovom nalogu.</p>');
    }

    Session::regenerate();
    $_SESSION['membership_id'] = $selected['membership_id'];
    $_SESSION['organization_id'] = $selected['organization_id'];
    $_SESSION['organization_name'] = $selected['organization_name'];
    Csrf::rotate();
    redirectTo('/app');
}

if ($path === '/logout' && $method === 'POST') {
    if (!Csrf::verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        renderPage('Istekla forma', '<p class="error">Forma je istekla. Osvežite stranicu.</p>');
    }
    Session::destroy();
    redirectTo('/login');
}

if ($path === '/app' && $method === 'GET') {
    if (!isset($_SESSION['user_id'], $_SESSION['membership_id'], $_SESSION['organization_id'])) {
        redirectTo('/login');
    }

    // Revalidate the active user, membership and organization on every
    // protected request. Session values alone are not proof of authorization.
    $memberships = (new AuthService())->activeMembershipsForUser((string) $_SESSION['user_id']);
    if (!$memberships) {
        Session::destroy();
        redirectTo('/login');
    }

    $activeMembership = null;
    foreach ($memberships as $membership) {
        if (
            hash_equals((string) $membership['membership_id'], (string) $_SESSION['membership_id'])
            && hash_equals((string) $membership['organization_id'], (string) $_SESSION['organization_id'])
        ) {
            $activeMembership = $membership;
            break;
        }
    }

    if ($activeMembership === null) {
        unset($_SESSION['membership_id'], $_SESSION['organization_id'], $_SESSION['organization_name']);
        $_SESSION['memberships'] = $memberships;
        redirectTo('/select-organization');
    }

    $_SESSION['organization_name'] = $activeMembership['organization_name'];
    $_SESSION['memberships'] = $memberships;

    $name = Html::escape((string) ($_SESSION['user_name'] ?? 'Korisnik'));
    $organization = Html::escape((string) ($_SESSION['organization_name'] ?? 'Organizacija'));
    renderPage('Kontrolna tabla', '
        <h2>Dobro došli, ' . $name . '</h2>
        <p>Aktivna organizacija: <strong>' . $organization . '</strong></p>
        <p>Identitet i organizacioni kontekst su aktivni. Sledeći modul je katalog artikala i dobavljača.</p>
        <form method="post" action="/logout">
            <input type="hidden" name="_csrf" value="' . Html::escape(Csrf::token()) . '">
            <button type="submit">Odjavi se</button>
        </form><div class="muted">PROCURA · Be Well pilot</div>');
}

if ($path === '/' && $method === 'GET') {
    redirectTo(isset($_SESSION['user_id']) ? '/app' : '/login');
}

http_response_code(404);
renderPage('Stranica nije pronađena', '<p>Tražena stranica ne postoji.</p>');
