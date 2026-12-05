<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

startAdminSession();
$error = '';
$notice = '';
$form = ['id' => '', 'starts_at' => '', 'destination_url' => ''];
$authenticated = ($_SESSION['authenticated'] ?? false) === true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Your form session expired. Reload the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'login') {
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            try {
                $adminSettings = appConfig()['admin'];
            } catch (RuntimeException $exception) {
                error_log((string) $exception);
                $adminSettings = null;
            }

            if ($adminSettings === null) {
                $error = 'Admin configuration is unavailable. Check config.php and the server log.';
            } elseif (
                !is_string($username)
                || !is_string($password)
                || !hash_equals($adminSettings['username'], $username)
                || !password_verify($password, $adminSettings['password_hash'])
            ) {
                $error = 'Invalid credentials or admin credentials are not configured.';
            } else {
                session_regenerate_id(true);
                $_SESSION['authenticated'] = true;
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: admin.php', true, 303);
                exit;
            }
        } elseif (!$authenticated) {
            $error = 'Please sign in before managing redirect rules.';
        } elseif ($action === 'logout') {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $cookie = session_get_cookie_params();
                setcookie(session_name(), '', [
                    'expires' => time() - 42000,
                    'path' => $cookie['path'],
                    'domain' => $cookie['domain'],
                    'secure' => $cookie['secure'],
                    'httponly' => $cookie['httponly'],
                    'samesite' => 'Lax',
                ]);
            }
            session_destroy();
            header('Location: admin.php', true, 303);
            exit;
        } elseif ($action === 'save') {
            $postedId = $_POST['id'] ?? '';
            $form['id'] = is_string($postedId) ? $postedId : 'invalid';
            $form['starts_at'] = is_string($_POST['starts_at'] ?? null) ? $_POST['starts_at'] : '';
            $form['destination_url'] = is_string($_POST['destination_url'] ?? null)
                ? trim($_POST['destination_url'])
                : '';

            try {
                $startsAt = amsterdamLocalToUtc($form['starts_at']);
                if (!isValidDestinationUrl($form['destination_url'])) {
                    throw new InvalidArgumentException('Enter an absolute HTTP or HTTPS destination URL.');
                }

                $pdo = database();
                if ($form['id'] === '') {
                    $statement = $pdo->prepare(
                        'INSERT INTO redirect_rules (starts_at, destination_url) VALUES (:starts_at, :destination_url)'
                    );
                    $notice = 'Rule added.';
                } else {
                    $id = filter_var($form['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($id === false) {
                        throw new InvalidArgumentException('The selected rule is invalid.');
                    }
                    $statement = $pdo->prepare(
                        'UPDATE redirect_rules SET starts_at = :starts_at, destination_url = :destination_url WHERE id = :id'
                    );
                    $statement->bindValue('id', $id, PDO::PARAM_INT);
                    $notice = 'Rule updated.';
                }

                $statement->bindValue('starts_at', $startsAt);
                $statement->bindValue('destination_url', $form['destination_url']);
                $statement->execute();
                header('Location: admin.php?saved=1', true, 303);
                exit;
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            } catch (RuntimeException $exception) {
                error_log((string) $exception);
                $error = $exception->getCode() === '23000'
                    ? 'A rule already starts at that instant.'
                    : 'Could not save the rule. Check the server log for details.';
            }
        } elseif ($action === 'delete') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $error = 'The selected rule is invalid.';
            } else {
                try {
                    $statement = database()->prepare('DELETE FROM redirect_rules WHERE id = :id');
                    $statement->execute(['id' => $id]);
                    header('Location: admin.php?deleted=1', true, 303);
                    exit;
                } catch (RuntimeException $exception) {
                    error_log((string) $exception);
                    $error = 'Could not delete the rule. Check the server log for details.';
                }
            }
        } else {
            $error = 'Unknown action.';
        }
    }
}

$authenticated = ($_SESSION['authenticated'] ?? false) === true;
$token = csrfToken();

if (!$authenticated) {
    http_response_code($error === '' ? 200 : 400);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Sign in | Redirector</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
    <main class="panel narrow">
        <h1>Redirector admin</h1>
        <?php if ($error !== ''): ?><p class="message error"><?= escape($error) ?></p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= escape($token) ?>">
            <input type="hidden" name="action" value="login">
            <label>Username <input name="username" autocomplete="username" required></label>
            <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
            <button type="submit">Sign in</button>
        </form>
    </main>
    </body>
    </html>
    <?php
    exit;
}

if (isset($_GET['saved'])) {
    $notice = 'Rule saved.';
} elseif (isset($_GET['deleted'])) {
    $notice = 'Rule deleted.';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['edit'])) {
    $editId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId === false) {
        $error = 'The selected rule is invalid.';
    } else {
        try {
            $statement = database()->prepare('SELECT id, starts_at, destination_url FROM redirect_rules WHERE id = :id');
            $statement->execute(['id' => $editId]);
            $rule = $statement->fetch();
            if ($rule === false) {
                $error = 'That rule no longer exists.';
            } else {
                $form = [
                    'id' => (string) $rule['id'],
                    'starts_at' => utcToAmsterdamInput((string) $rule['starts_at']),
                    'destination_url' => (string) $rule['destination_url'],
                ];
            }
        } catch (RuntimeException $exception) {
            error_log((string) $exception);
            $error = 'Could not load the rule. Check the server log for details.';
        }
    }
}

try {
    $rules = database()->query('SELECT id, starts_at, destination_url FROM redirect_rules ORDER BY starts_at ASC')->fetchAll();
} catch (RuntimeException $exception) {
    error_log((string) $exception);
    http_response_code(503);
    $rules = [];
    $error = 'Could not load redirect rules. Check the server log for details.';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage redirects</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main class="container">
    <header class="topbar">
        <div><h1>Redirect rules</h1><p>Only requests to <code>/</code> are redirected.</p></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= escape($token) ?>">
            <input type="hidden" name="action" value="logout">
            <button class="secondary" type="submit">Sign out</button>
        </form>
    </header>

    <?php if ($error !== ''): ?><p class="message error"><?= escape($error) ?></p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="message success"><?= escape($notice) ?></p><?php endif; ?>
    <p class="hint">Times use Europe/Amsterdam. Each rule remains active until the next rule starts. Before the first rule, visitors see the fallback page.</p>

    <section class="panel">
        <h2><?= $form['id'] === '' ? 'Add a rule' : 'Edit rule' ?></h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= escape($token) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= escape($form['id']) ?>">
            <label>Start date and time (Europe/Amsterdam)
                <input type="datetime-local" name="starts_at" value="<?= escape($form['starts_at']) ?>" step="60" required>
            </label>
            <label>Destination URL
                <input type="url" name="destination_url" value="<?= escape($form['destination_url']) ?>" placeholder="https://example.com/" maxlength="2048" required>
            </label>
            <div class="actions">
                <button type="submit"><?= $form['id'] === '' ? 'Add rule' : 'Save changes' ?></button>
                <?php if ($form['id'] !== ''): ?><a class="button secondary" href="admin.php">Cancel</a><?php endif; ?>
            </div>
        </form>
    </section>

    <section class="panel">
        <h2>Schedule</h2>
        <?php if ($rules === []): ?>
            <p>No rules configured. The fallback page is currently shown.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Starts (Amsterdam)</th><th>Destination</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($rules as $rule): ?>
                        <tr>
                            <td><?= escape(utcToAmsterdamInput((string) $rule['starts_at'])) ?></td>
                            <td class="url"><?= escape((string) $rule['destination_url']) ?></td>
                            <td class="actions">
                                <a href="admin.php?edit=<?= (int) $rule['id'] ?>">Edit</a>
                                <form method="post" onsubmit="return confirm('Delete this rule?')">
                                    <input type="hidden" name="csrf_token" value="<?= escape($token) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int) $rule['id'] ?>">
                                    <button class="link danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
