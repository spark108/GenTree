<?php

declare(strict_types=1);

use GenTree\Database;
use GenTree\AccountRepository;
use GenTree\AiSettings;
use GenTree\ChatGptAi;
use GenTree\ChatGptSettings;
use GenTree\FamilyRepository;
use GenTree\ImmichClient;
use GenTree\ImmichSettings;
use GenTree\PersonIdentityRepository;
use GenTree\PersonAi;
use GenTree\PersonTransfer;
use GenTree\PasswordAuth;
use GenTree\TreeRepository;
use Alathea\Client\AlatheaAuthClient;

require dirname(__DIR__) . '/vendor/autoload.php';

$uri = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (str_starts_with($uri, '/assets/') && is_file(__DIR__ . $uri)) {
    return false;
}

PasswordAuth::startSession();
$database = new Database();
$accountRepository = new AccountRepository($database->pdo());
$auth = new PasswordAuth($database->pdo());
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' blob: data:; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

$alatheaSettings = $accountRepository->alatheaSettings();
if ($uri === '/auth/login') {
    if ($method !== 'GET') {
        http_response_code(405);
        exit('Метод не поддерживается.');
    }
    if ($auth->isAuthenticated()) {
        header('Location: /');
        exit;
    }
    if (!$alatheaSettings['enabled']) {
        $_SESSION['oauth_error'] = 'Вход через Alathea пока не настроен.';
        header('Location: /login');
        exit;
    }
    $next = safeNextPath((string) ($_GET['next'] ?? '/'));
    $state = AlatheaAuthClient::generateState();
    AlatheaAuthClient::rememberState($state);
    $_SESSION['alathea_oauth_next'] = $next;
    $client = new AlatheaAuthClient($alatheaSettings['client_id'], alatheaCallbackUrl());
    header('Location: ' . $client->authorizationUrl($state));
    exit;
}

if ($uri === '/auth/callback') {
    if ($method !== 'GET') {
        http_response_code(405);
        exit('Метод не поддерживается.');
    }
    try {
        if (!$alatheaSettings['enabled']) throw new RuntimeException('Внешний вход не настроен.');
        if (!AlatheaAuthClient::validateState(isset($_GET['state']) ? (string) $_GET['state'] : null)) {
            throw new RuntimeException('Состояние авторизации устарело.');
        }
        $code = trim((string) ($_GET['code'] ?? ''));
        if ($code === '' || isset($_GET['error'])) throw new RuntimeException('Авторизация была отменена.');
        $credentials = $accountRepository->alatheaCredentials();
        $client = new AlatheaAuthClient(
            $credentials['client_id'],
            alatheaCallbackUrl(),
            $credentials['client_secret']
        );
        $token = $client->exchangeCode($code);
        $accessToken = (string) ($token['access_token'] ?? '');
        if ($accessToken === '') throw new RuntimeException('Сервис не вернул токен доступа.');
        $profile = $client->userinfo($accessToken);
        $accountId = $accountRepository->findOrCreateAlatheaAccount($profile);
        if (!$auth->loginAccount($accountId)) throw new RuntimeException('Не удалось открыть учётную запись.');
        $next = safeNextPath((string) ($_SESSION['alathea_oauth_next'] ?? '/'));
        unset($_SESSION['alathea_oauth_next']);
        header('Location: ' . $next);
        exit;
    } catch (Throwable $exception) {
        error_log('Alathea OAuth: ' . $exception->getMessage());
        unset($_SESSION['alathea_oauth_next'], $_SESSION['alathea_oauth_state']);
        $_SESSION['oauth_error'] = 'Не удалось войти через Alathea. Повторите попытку.';
        header('Location: /login');
        exit;
    }
}

if ($uri === '/login') {
    if ($auth->isAuthenticated()) {
        header('Location: /');
        exit;
    }
    $next = safeNextPath((string) ($_POST['next'] ?? $_GET['next'] ?? '/'));
    $error = (string) ($_SESSION['oauth_error'] ?? '');
    unset($_SESSION['oauth_error']);
    if ($method === 'POST') {
        if (!$auth->verifyCsrf((string) ($_POST['csrf_token'] ?? ''))) {
            $error = 'Сессия устарела. Повторите вход.';
        } elseif ($auth->secondsUntilRetry() > 0) {
            $error = 'Слишком много попыток. Подождите немного.';
        } elseif ($auth->login((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''))) {
            header('Location: ' . $next);
            exit;
        } else {
            $error = $auth->secondsUntilRetry() > 0
                ? 'Слишком много попыток. Вход временно заблокирован.'
                : 'Неверный пароль.';
        }
    }
    renderLoginPage($auth, $next, $error, (bool) $alatheaSettings['enabled']);
}

if (!$auth->isAuthenticated()) {
    if (str_starts_with($uri, '/api/')) {
        header('Content-Type: application/json; charset=utf-8');
        respond(['error' => 'Требуется вход.'], 401);
    }
    $next = rawurlencode(safeNextPath($_SERVER['REQUEST_URI'] ?? '/'));
    header('Location: /login?next=' . $next);
    exit;
}

$currentAccount = $auth->currentAccount();
$accountId = $currentAccount['id'];
$treeRepository = new TreeRepository($database->pdo());
$availableTrees = $treeRepository->forAccount($currentAccount);
$primaryTreeId = (int) ($currentAccount['primary_tree_id'] ?? TreeRepository::MAIN_ID);
if (empty($availableTrees[$primaryTreeId]['can_be_primary'])) {
    $primaryTreeId = TreeRepository::MAIN_ID;
}
$requestedTreeId = array_key_exists('tree', $_GET)
    ? filter_var($_GET['tree'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : $primaryTreeId;
$treeAvailable = $requestedTreeId !== false && isset($availableTrees[$requestedTreeId]);
$activeTree = $availableTrees[$treeAvailable ? $requestedTreeId : $primaryTreeId];
$treeId = $activeTree['id'];
$canEditTree = $activeTree['can_edit'];
$accountTreeId = $treeAvailable && $auth->isAdmin() && ($treeId === TreeRepository::MAIN_ID || $activeTree['can_manage'])
    ? $treeId : null;
$repository = new FamilyRepository($database->pdo(), $treeId);
$aiSettings = new AiSettings($database->pdo());
$immichSettings = new ImmichSettings($database->pdo());
$treeUrl = static fn (string $path, ?int $id = null): string =>
    $path . (str_contains($path, '?') ? '&' : '?') . 'tree=' . ($id ?? $treeId);

if ($uri === '/logout' && $method === 'POST') {
    if (!$auth->verifyCsrf((string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('Недействительный запрос.');
    }
    $auth->logout();
    header('Location: /login');
    exit;
}

if (preg_match('#^/media/([a-zA-Z0-9._-]+)$#', $uri, $mediaMatch)) {
    if (!$treeRepository->mediaIsAccessible($uri, $availableTrees)) {
        http_response_code(404);
        exit('Файл не найден.');
    }
    serveProtectedMedia($mediaMatch[1]);
}

if ($uri === '/uploads' || str_starts_with($uri, '/uploads/')) {
    http_response_code(404);
    exit('Файл не найден.');
}

$passwordChangeError = '';
$passwordChangeSuccess = isset($_GET['changed']) ? 'Пароль изменён. Остальные активные сеансы завершены.' : '';
if ($uri === '/change-password' && $method === 'POST' && $treeAvailable) {
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmation = (string) ($_POST['new_password_confirmation'] ?? '');
    try {
        if (!$auth->verifyCsrf((string) ($_POST['csrf_token'] ?? ''))) {
            $passwordChangeError = 'Сессия устарела. Повторите попытку.';
        } elseif ($newPassword !== $confirmation) {
            $passwordChangeError = 'Новый пароль и подтверждение не совпадают.';
        } elseif (!$auth->changePassword($currentPassword, $newPassword)) {
            $passwordChangeError = 'Текущий пароль указан неверно.';
        } else {
            header('Location: ' . $treeUrl('/change-password?changed=1'));
            exit;
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $passwordChangeError = $exception->getMessage();
    }
}

$immichError = '';
if ($uri === '/immich' && $method === 'POST' && $treeAvailable) {
    try {
        if (!$auth->verifyCsrf((string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Сессия устарела. Повторите попытку.');
        }
        $immichSettings->save($accountId, $auth->isAdmin(), $_POST);
        header('Location: ' . $treeUrl('/immich?saved=1'));
        exit;
    } catch (InvalidArgumentException $exception) {
        $immichError = $exception->getMessage();
    }
}

$accountError = '';
$accountSuccess = (string) ($_SESSION['account_success'] ?? '');
unset($_SESSION['account_success']);
if ($uri === '/accounts' && $method === 'GET') {
    header('Location: ' . $treeUrl('/settings'));
    exit;
}
if (in_array($uri, ['/settings', '/accounts'], true) && $treeAvailable) {
    if (!$auth->isAdmin()) {
        http_response_code(403);
        $route = 'forbidden';
    } elseif ($method === 'POST') {
        try {
            if (!$auth->verifyCsrf((string) ($_POST['csrf_token'] ?? ''))) {
                throw new InvalidArgumentException('Сессия устарела. Повторите попытку.');
            }
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'create') {
                $accountRepository->create($_POST, $accountTreeId);
                $_SESSION['account_success'] = 'Учётная запись создана.';
            } elseif ($action === 'update') {
                $accountRepository->update((int) ($_POST['account_id'] ?? 0), $_POST, $accountTreeId);
                $_SESSION['account_success'] = 'Учётная запись обновлена.';
            } elseif ($action === 'delete') {
                $accountRepository->delete((int) ($_POST['account_id'] ?? 0), (int) $currentAccount['id']);
                $_SESSION['account_success'] = 'Учётная запись удалена.';
            } elseif ($action === 'update_defaults') {
                if ($accountTreeId === null) throw new InvalidArgumentException('Недостаточно прав для изменения настроек дерева.');
                $repository->updateTreeSettings([
                    'default_tree_view_mode' => $_POST['default_tree_view_mode'] ?? '',
                    'default_show_ghost_cards' => $_POST['default_show_ghost_cards'] ?? '0',
                    'default_tree_line_style' => $_POST['default_tree_line_style'] ?? '',
                ]);
                $_SESSION['account_success'] = 'Настройки дерева по умолчанию сохранены.';
            } elseif ($action === 'update_alathea') {
                $accountRepository->updateAlatheaSettings($_POST);
                $_SESSION['account_success'] = 'Настройки входа через Alathea сохранены.';
            } elseif ($action === 'update_ai') {
                $provider = $aiSettings->save($_POST);
                $_SESSION['account_success'] = 'Настройки ИИ сохранены.';
                header('Location: ' . $treeUrl('/settings?ai_tab=' . $provider) . '#ai-settings');
                exit;
            } else {
                throw new InvalidArgumentException('Неизвестное действие.');
            }
            header('Location: ' . $treeUrl('/settings'));
            exit;
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $accountError = $exception->getMessage();
        }
    }
}

if (str_starts_with($uri, '/api/')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    try {
        $treeManagement = str_starts_with($uri, '/api/trees/');
        if (!$treeManagement) {
            if (!$treeAvailable) {
                respond(['error' => 'Дерево не найдено.'], 404);
            }
            if ($uri === '/api/ai/chatgpt/models' && $method === 'POST') {
                if (!$auth->isAdmin() || !$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                    respond(['error' => 'Откройте настройки с правами администратора.'], 403);
                }
                $body = file_get_contents('php://input', false, null, 0, 16385) ?: '';
                if (strlen($body) > 16384) respond(['error' => 'Запрос превышает допустимый размер.'], 413);
                $payload = json_decode($body, true);
                if (!is_array($payload)) throw new InvalidArgumentException('Некорректный формат запроса.');
                $key = ChatGptSettings::key($payload['key'] ?? '');
                if ($key === '') $key = $aiSettings->load()['chatgpt']['api_key'];
                if ($key === '') throw new InvalidArgumentException('Введите ключ OpenAI, чтобы получить модели проекта.');
                session_write_close();
                try {
                    respond(['models' => (new ChatGptAi())->models($key)]);
                } catch (RuntimeException $exception) {
                    respond(['error' => $exception->getMessage()], 502);
                }
            }
            if ($method !== 'GET' && !$canEditTree && $uri !== '/api/tree-preferences') {
                respond(['error' => 'Недостаточно прав для изменения данных.'], 403);
            }
        }

        if (str_starts_with($uri, '/api/immich/') && $method === 'GET') {
            $config = $immichSettings->load($accountId);
            if ($config['key'] === '') {
                respond(['error' => 'Подключите свой ключ API в разделе Immich.'], 403);
            }
            session_write_close();
            $immich = new ImmichClient($config['url'], $config['key']);
            try {
                if ($uri === '/api/immich/people') {
                    respond($immich->people($_GET['name'] ?? null));
                }
                if ($uri === '/api/immich/photos') {
                    respond($immich->photos($_GET['person'] ?? null, $_GET['page'] ?? 1));
                }
                if (preg_match('#^/api/immich/media/(face|thumbnail|preview)/([a-fA-F0-9-]+)$#D', $uri, $image)) {
                    $media = $immich->image($image[1], $image[2]);
                    header('Content-Type: ' . $media['type']);
                    header('Cross-Origin-Resource-Policy: same-origin');
                    echo $media['body'];
                    exit;
                }
            } catch (RuntimeException $exception) {
                respond(['error' => $exception->getMessage()], 502);
            }
            respond(['error' => 'Маршрут не найден.'], 404);
        }

        if ($method === 'GET' && preg_match('#^/api/person/(\d+)/export$#', $uri, $matches)) {
            respond((new PersonTransfer($repository))->export((int) $matches[1]));
        }
        if (preg_match('#^/api/person(?:/(\d+))?/import$#', $uri, $matches)) {
            $targetId = isset($matches[1]) ? (int) $matches[1] : null;
            if ($method === ($targetId === null ? 'POST' : 'PUT')) {
                if (!$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                    respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
                }
                $json = file_get_contents('php://input', false, null, 0, PersonTransfer::MAX_JSON_BYTES + 1);
                if ($json === false) {
                    throw new InvalidArgumentException('Не удалось прочитать JSON.');
                }
                if (strlen($json) > PersonTransfer::MAX_JSON_BYTES) {
                    respond(['error' => 'Объём JSON превышает 8 МБ.'], 413);
                }
                $transfer = new PersonTransfer($repository);
                respond(['id' => $transfer->import($targetId, $json)], $targetId === null ? 201 : 200);
            }
        }

        $input = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')
            ? (json_decode(file_get_contents('php://input'), true) ?: [])
            : $_POST;
        if (!is_array($input)) {
            throw new InvalidArgumentException('Некорректный формат запроса.');
        }

        if ($treeManagement) {
            if ($method !== 'GET' && !$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
            }
            if ($uri === '/api/trees/new' && $method === 'GET') {
                respond($treeRepository->formData($accountId, null));
            }
            if ($uri === '/api/trees/new' && $method === 'POST') {
                respond(['id' => $treeRepository->save($currentAccount, null, $input)], 201);
            }
            if ($uri === '/api/trees/primary' && $method === 'PUT') {
                $id = filter_var($input['tree_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || empty($availableTrees[$id]['can_be_primary'])) {
                    throw new InvalidArgumentException('Основным можно сделать только публичное дерево или дерево архива.');
                }
                $treeRepository->setPrimary($accountId, $id);
                respond(['id' => $id]);
            }
            if (preg_match('#^/api/trees/(\d+)$#', $uri, $matches)) {
                $id = (int) $matches[1];
                if (!isset($availableTrees[$id])) respond(['error' => 'Дерево не найдено.'], 404);
                if ($method === 'DELETE' && $id === TreeRepository::MAIN_ID) {
                    respond(['error' => 'Основное дерево архива нельзя удалить.'], 403);
                }
                if (!$availableTrees[$id]['can_manage']) respond(['error' => 'Недостаточно прав для настройки дерева.'], 403);
                if ($method === 'GET') respond($treeRepository->formData($accountId, $id));
                if ($method === 'PUT') respond(['id' => $treeRepository->save($currentAccount, $id, $input)]);
                if ($method === 'DELETE') {
                    foreach ($treeRepository->delete($currentAccount, $id) as $photo) {
                        if (!preg_match('#^/media/([a-zA-Z0-9_-][a-zA-Z0-9._-]*)$#D', $photo, $file)) continue;
                        $path = dirname(__DIR__) . '/var/uploads/' . $file[1];
                        if (is_file($path) && !@unlink($path)) {
                            error_log('Failed to remove an uploaded photo after deleting tree ' . $id);
                        }
                    }
                    respond(['ok' => true]);
                }
            }
            respond(['error' => 'Маршрут не найден.'], 404);
        }

        if ($uri === '/api/tree' && $method === 'GET') {
            $treePayload = $repository->tree();
            $settings = $treePayload['settings'];
            $freeLayout = $currentAccount['free_layout_enabled'] ?? $settings['default_free_layout_enabled'];
            $treePayload['current_account'] = [
                'id' => $accountId,
                'username' => $currentAccount['username'],
                'role' => $currentAccount['role'],
                'person_id' => $accountRepository->linkedPersonId($accountId, $treeId),
                'tree_view_mode' => $freeLayout ? 'free' : ($currentAccount['tree_view_mode'] ?? $settings['default_tree_view_mode']),
                'show_ghost_cards' => (int) ($currentAccount['show_ghost_cards'] ?? $settings['default_show_ghost_cards']),
                'tree_line_style' => $currentAccount['tree_line_style'] ?? $settings['default_tree_line_style'],
            ];
            $treePayload['free_positions'] = $repository->treePositions();
            respond($treePayload);
        }
        if ($uri === '/api/tree-settings' && $method === 'PUT') {
            respond($repository->updateTreeSettings($input));
        }
        if ($uri === '/api/person/ai-fill' && $method === 'POST') {
            if (!$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
            }
            $config = $aiSettings->load();
            if (!AiSettings::enabled($config)) {
                respond(['error' => 'Настройте API ИИ в разделе «Настройки».'], 503);
            }
            session_write_close();
            try {
                respond((new PersonAi())->suggest($config, $input));
            } catch (RuntimeException $exception) {
                respond(['error' => $exception->getMessage()], 502);
            }
        }
        if ($uri === '/api/tree-preferences' && $method === 'PUT') {
            respond($accountRepository->updateTreePreferences($accountId, $input));
        }
        if ($uri === '/api/tree-positions' && $method === 'PUT') {
            respond(['positions' => $repository->setTreePositions($input['positions'] ?? [])]);
        }
        if (preg_match('#^/api/tree-position/(\d+)$#', $uri, $matches) && $method === 'PUT') {
            respond($repository->setTreePosition((int) $matches[1], $input));
        }
        if ($uri === '/api/person' && $method === 'POST') {
            if ((array_key_exists('alternate_names', $input) || array_key_exists('titles', $input))
                && !$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
            }
            respond($repository->createPerson($input), 201);
        }
        if (preg_match('#^/api/person/(\d+)/(alternate-names|titles)(?:/(\d+))?$#', $uri, $matches)) {
            if ($method !== 'GET' && !$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
            }
            $personId = (int) $matches[1];
            $collection = str_replace('-', '_', $matches[2]);
            $entryId = isset($matches[3]) ? (int) $matches[3] : null;
            $identity = new PersonIdentityRepository($database->pdo(), $treeId);
            if ($method === 'POST' && $entryId === null) {
                respond($identity->create($personId, $collection, $input), 201);
            }
            if ($method === 'PUT' && $entryId !== null) {
                respond($identity->update($personId, $collection, $entryId, $input));
            }
            if ($method === 'DELETE' && $entryId !== null) {
                $identity->delete($personId, $collection, $entryId);
                respond(['ok' => true]);
            }
        }
        if (preg_match('#^/api/person/(\d+)/photo$#', $uri, $matches) && $method === 'POST') {
            respond(uploadPhoto($repository, (int) $matches[1]), 201);
        }
        if (preg_match('#^/api/person/(\d+)$#', $uri, $matches)) {
            $id = (int) $matches[1];
            if ($method === 'PUT') {
                if ((array_key_exists('alternate_names', $input) || array_key_exists('titles', $input))
                    && !$auth->verifyCsrf((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                    respond(['error' => 'Сессия устарела. Обновите страницу.'], 403);
                }
                respond($repository->updatePerson($id, $input));
            }
            if ($method === 'DELETE') {
                $repository->deletePerson($id);
                respond(['ok' => true]);
            }
        }
        if ($uri === '/api/relationship' && $method === 'POST') {
            respond($repository->createRelationship($input), 201);
        }
        if (preg_match('#^/api/relationship/(\d+)$#', $uri, $matches) && $method === 'DELETE') {
            $repository->deleteRelationship((int) $matches[1]);
            respond(['ok' => true]);
        }

        respond(['error' => 'Маршрут не найден.'], 404);
    } catch (InvalidArgumentException $exception) {
        respond(['error' => $exception->getMessage()], 422);
    } catch (Throwable $exception) {
        error_log((string) $exception);
        respond(['error' => 'Внутренняя ошибка сервера.'], 500);
    }
}

if ($uri !== '/' && is_file(__DIR__ . $uri)) {
    return false;
}

$route = $route ?? match (true) {
    $uri === '/' => 'dashboard',
    $uri === '/people' => 'people',
    $uri === '/people/new' => 'editor',
    (bool) preg_match('#^/people/\d+/edit$#', $uri) => 'editor',
    $uri === '/tree' => 'tree',
    $uri === '/change-password' => 'change-password',
    $uri === '/immich' => 'immich',
    $uri === '/settings' => 'settings',
    default => 'not-found',
};
if (!$treeAvailable) {
    $route = 'not-found';
} elseif ($route === 'editor' && !$canEditTree) {
    http_response_code(403);
    $route = 'forbidden';
} elseif ($route === 'editor' && preg_match('#^/people/(\d+)/edit$#', $uri, $matches)) {
    try {
        $repository->findPerson((int) $matches[1]);
    } catch (InvalidArgumentException) {
        $route = 'not-found';
    }
}
if ($route === 'not-found') {
    http_response_code(404);
}
$immichConfig = $immichSettings->load($accountId);
$immichGallery = $immichConfig['key'] !== '' && in_array($route, ['people', 'editor'], true);
$switchPath = match ($route) {
    'dashboard' => '/',
    'people' => '/people',
    default => '/tree',
};

$titles = [
    'dashboard' => 'Обзор семейного архива',
    'people' => 'Люди',
    'editor' => 'Редактор человека',
    'tree' => 'Генеалогическое древо',
    'change-password' => 'Смена пароля',
    'immich' => 'Подключение Immich',
    'settings' => 'Настройки',
    'forbidden' => 'Доступ запрещён',
    'not-found' => 'Страница не найдена',
];

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function safeNextPath(string $path): string
{
    if (
        $path === ''
        || !str_starts_with($path, '/')
        || str_starts_with($path, '//')
        || str_contains($path, '\\')
        || preg_match('/[\x00-\x1F\x7F]/', $path)
    ) {
        return '/';
    }
    $parsedPath = parse_url($path, PHP_URL_PATH);
    if ($parsedPath === '/login' || $parsedPath === '/logout' || str_starts_with((string) $parsedPath, '/auth/')) {
        return '/';
    }
    return substr($path, 0, 1000);
}

function alatheaCallbackUrl(): string
{
    $configuredOrigin = rtrim((string) getenv('GENTREE_BASE_URL'), '/');
    if ($configuredOrigin !== '' && filter_var($configuredOrigin, FILTER_VALIDATE_URL)) {
        return $configuredOrigin . '/auth/callback';
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $host)) $host = '127.0.0.1';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host . '/auth/callback';
}

function renderLoginPage(PasswordAuth $auth, string $next, string $error, bool $alatheaEnabled): never
{
    $csrf = htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8');
    $safeNext = htmlspecialchars($next, ENT_QUOTES, 'UTF-8');
    $safeError = htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
    $cssVersion = (int) filemtime(__DIR__ . '/assets/app.css');
    $alatheaUrl = htmlspecialchars('/auth/login?next=' . rawurlencode($next), ENT_QUOTES, 'UTF-8');
    $alatheaButton = $alatheaEnabled
        ? '<div class="login-divider"><span>или</span></div><a class="button alathea-login" href="' . $alatheaUrl . '">Войти через Alathea</a>'
        : '';
    echo <<<HTML
    <!doctype html>
    <html lang="ru">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#f3efe7">
        <title>Вход — Наша история</title>
        <link rel="stylesheet" href="/assets/app.css?v={$cssVersion}">
    </head>
    <body class="login-page">
        <main class="login-shell">
            <section class="login-card">
                <h1>Вход</h1>
                <form method="post" action="/login">
                    <input type="hidden" name="csrf_token" value="{$csrf}">
                    <input type="hidden" name="next" value="{$safeNext}">
                    <label>Имя пользователя
                        <input type="text" name="username" required autofocus autocomplete="username">
                    </label>
                    <label>Пароль
                        <input type="password" name="password" required autocomplete="current-password">
                    </label>
                    <p class="login-error" role="alert">{$safeError}</p>
                    <button class="button primary" type="submit">Войти</button>
                </form>
                {$alatheaButton}
            </section>
        </main>
    </body>
    </html>
    HTML;
    exit;
}

function serveProtectedMedia(string $filename): never
{
    $directory = dirname(__DIR__) . '/var/uploads';
    $path = $directory . DIRECTORY_SEPARATOR . basename($filename);
    if (!is_file($path)) {
        http_response_code(404);
        exit('Файл не найден.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
    readfile($path);
    exit;
}

function uploadPhoto(FamilyRepository $repository, int $personId): array
{
    $repository->findPerson($personId);
    if (
        !isset($_FILES['photo_original'], $_FILES['photo_cropped'])
        || $_FILES['photo_original']['error'] !== UPLOAD_ERR_OK
        || $_FILES['photo_cropped']['error'] !== UPLOAD_ERR_OK
    ) {
        throw new InvalidArgumentException('Подготовьте и обрежьте фотографию.');
    }

    $original = $_FILES['photo_original'];
    $cropped = $_FILES['photo_cropped'];
    if ((int) $original['size'] > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Фотография должна быть меньше 5 МБ.');
    }

    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $originalMime = (new finfo(FILEINFO_MIME_TYPE))->file($original['tmp_name']);
    $croppedMime = (new finfo(FILEINFO_MIME_TYPE))->file($cropped['tmp_name']);
    if (!isset($extensions[$originalMime]) || !isset($extensions[$croppedMime])) {
        throw new InvalidArgumentException('Поддерживаются JPG, PNG и WebP.');
    }

    $directory = dirname(__DIR__) . '/var/uploads';
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }
    $token = bin2hex(random_bytes(6));
    $originalFilename = sprintf('person-%d-%s-original.%s', $personId, $token, $extensions[$originalMime]);
    $croppedFilename = sprintf('person-%d-%s-preview.%s', $personId, $token, $extensions[$croppedMime]);
    $originalTarget = $directory . '/' . $originalFilename;
    $croppedTarget = $directory . '/' . $croppedFilename;
    if (!move_uploaded_file($original['tmp_name'], $originalTarget)) {
        throw new RuntimeException('Не удалось сохранить фотографию.');
    }
    if (!move_uploaded_file($cropped['tmp_name'], $croppedTarget)) {
        @unlink($originalTarget);
        throw new RuntimeException('Не удалось сохранить обрезанное превью.');
    }

    try {
        return $repository->setPhoto($personId, '/media/' . $originalFilename, '/media/' . $croppedFilename);
    } catch (Throwable $exception) {
        @unlink($originalTarget);
        @unlink($croppedTarget);
        throw $exception;
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f3efe7">
    <title><?= htmlspecialchars($titles[$route]) ?> — <?= htmlspecialchars($activeTree['name']) ?></title>
    <meta name="description" content="Цифровой семейный архив">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700&family=Prata&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/app.css?v=<?= (int) filemtime(__DIR__ . '/assets/app.css') ?>">
</head>
<body data-route="<?= $route ?>" data-tree-id="<?= $treeId ?>" data-tree-edit="<?= $canEditTree ? '1' : '0' ?>">
    <header class="topbar">
        <a class="brand" href="<?= htmlspecialchars($treeUrl('/')) ?>" aria-label="На главную">
            <span class="brand-mark" aria-hidden="true">В</span>
            <span>
                <strong>Наша история</strong>
                <small>Семейный архив</small>
            </span>
        </a>

        <nav class="main-nav" id="mainNav" aria-label="Основное меню">
            <a href="<?= htmlspecialchars($treeUrl('/')) ?>" class="<?= $route === 'dashboard' ? 'active' : '' ?>">Обзор</a>
            <a href="<?= htmlspecialchars($treeUrl('/people')) ?>" class="<?= in_array($route, ['people', 'editor'], true) ? 'active' : '' ?>">Люди</a>
            <a href="<?= htmlspecialchars($treeUrl('/tree')) ?>" class="<?= $route === 'tree' ? 'active' : '' ?>">Древо</a>
            <a href="<?= htmlspecialchars($treeUrl('/change-password')) ?>" class="<?= $route === 'change-password' ? 'active' : '' ?>">Пароль</a>
            <?php if ($auth->isAdmin() || $immichConfig['url'] !== ''): ?>
                <a href="<?= htmlspecialchars($treeUrl('/immich')) ?>" class="<?= $route === 'immich' ? 'active' : '' ?>">Immich</a>
            <?php endif; ?>
            <?php if ($auth->isAdmin()): ?>
                <a href="<?= htmlspecialchars($treeUrl('/settings')) ?>" class="<?= $route === 'settings' ? 'active' : '' ?>">Настройки</a>
            <?php endif; ?>
            <form class="nav-logout" method="post" action="/logout">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit">Выйти</button>
            </form>
        </nav>

        <div class="top-actions">
            <?php if ($route === 'people'): ?>
                <label class="search">
                    <span aria-hidden="true">⌕</span>
                    <input id="peopleSearch" type="search" placeholder="Имя или титул" aria-label="Поиск людей по имени или титулу" autocomplete="off">
                </label>
            <?php endif; ?>
            <details class="tree-switcher" id="treeSwitcher" data-switch-path="<?= $switchPath ?>">
                <summary class="button ghost tree-switcher-toggle">
                    <span class="sr-only">Выбрать дерево. Текущее дерево</span>
                    <span class="tree-switcher-name"><?= htmlspecialchars($activeTree['name']) ?></span>
                    <span aria-hidden="true">▾</span>
                </summary>
                <div class="tree-switcher-panel">
                    <ul class="tree-switcher-list" aria-label="Доступные деревья">
                        <?php foreach ($availableTrees as $tree): ?>
                            <li>
                                <a href="<?= htmlspecialchars($treeUrl($switchPath, $tree['id'])) ?>"<?= $tree['id'] === $treeId ? ' aria-current="true"' : '' ?>>
                                    <span><?= htmlspecialchars($tree['name']) ?></span>
                                    <small><?= $tree['id'] === $primaryTreeId ? 'По умолчанию · ' : '' ?><?= $tree['can_edit'] ? 'Редактирование' : 'Чтение' ?></small>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($activeTree['can_be_primary'] && $treeId !== $primaryTreeId): ?>
                        <button id="setPrimaryTree" type="button">Сделать основным</button>
                    <?php endif; ?>
                    <?php if ($activeTree['can_manage']): ?>
                        <button id="editTree" type="button">Параметры дерева</button>
                    <?php endif; ?>
                    <button class="tree-switcher-create" id="createTree" type="button">Создать дерево</button>
                </div>
            </details>
            <?php if (in_array($route, ['dashboard', 'people', 'editor', 'tree'], true) && $canEditTree): ?>
                <a class="button primary button-link" href="<?= htmlspecialchars($treeUrl('/people/new')) ?>"><span>＋</span> Добавить</a>
            <?php endif; ?>
            <form class="logout-form" method="post" action="/logout">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <button class="logout-button" type="submit">Выйти</button>
            </form>
        </div>
        <button class="mobile-menu-button" id="mobileMenuButton" type="button" aria-label="Открыть меню" aria-controls="mainNav" aria-expanded="false">☰</button>
    </header>

    <?php if ($route === 'dashboard'): ?>
        <main class="page-shell" id="dashboardPage">
            <section class="stat-grid" id="statsGrid" aria-label="Статистика">
                <div class="skeleton-card"></div><div class="skeleton-card"></div><div class="skeleton-card"></div><div class="skeleton-card"></div>
            </section>
            <section class="dashboard-grid">
                <article class="surface health-card">
                    <div class="section-title">
                        <div><p class="eyebrow">Качество архива</p><h2>Что нужно дополнить</h2></div>
                        <span class="score-ring" id="scoreRing"><strong>—</strong><small>готово</small></span>
                    </div>
                    <div id="issuesList" class="issues-list"></div>
                </article>
                <article class="surface recent-card">
                    <div class="section-title">
                        <div><p class="eyebrow">Быстрый доступ</p><h2>Последние поколения</h2></div>
                        <a href="<?= htmlspecialchars($treeUrl('/people')) ?>">Все люди →</a>
                    </div>
                    <div id="recentPeople" class="recent-people"></div>
                </article>
            </section>
        </main>
    <?php elseif ($route === 'people'): ?>
        <main class="page-shell">
            <section class="page-heading compact-heading">
                <div><p class="eyebrow">Семейный архив</p><h1>Люди</h1></div>
                <p class="heading-copy"><span id="peopleTotal">—</span> записей в дереве.<?= $canEditTree ? ' Откройте карточку для редактирования или добавьте новую ветвь семьи.' : '' ?></p>
            </section>
            <section class="surface people-surface">
                <div class="list-toolbar">
                    <div class="filter-tabs" role="tablist">
                        <button class="active" data-filter="all" type="button">Все</button>
                        <button data-filter="alive" type="button">Живущие</button>
                        <button data-filter="deceased" type="button">Память</button>
                        <button data-filter="incomplete" type="button">Нужно дополнить</button>
                    </div>
                    <div class="people-list-actions">
                        <select id="peopleSort" aria-label="Сортировка">
                            <option value="name">По фамилии</option>
                            <option value="oldest">Сначала старшие</option>
                            <option value="youngest">Сначала младшие</option>
                        </select>
                        <?php if ($canEditTree): ?><button class="button ghost" type="button" data-person-import>Импорт JSON</button><?php endif; ?>
                    </div>
                </div>
                <div class="people-table-wrap">
                    <table class="people-table">
                        <thead><tr><th>Человек</th><th>Пол</th><th>Годы жизни</th><th>Место</th><th>Связи</th><th><span class="sr-only">Действия</span></th></tr></thead>
                        <tbody id="peopleTableBody"></tbody>
                    </table>
                    <div class="empty-state" id="peopleEmpty" hidden><span>⌕</span><h2>Никого не найдено</h2><p>Измените поиск или выбранный фильтр.</p></div>
                </div>
            </section>
        </main>
    <?php elseif ($route === 'editor'): ?>
        <?php
            $editorAiConfig = $aiSettings->load();
            $aiEnabled = AiSettings::enabled($editorAiConfig);
        ?>
        <main class="page-shell editor-shell">
            <div class="breadcrumbs"><a href="<?= htmlspecialchars($treeUrl('/people')) ?>">Люди</a><span>›</span><span id="editorCrumb">Редактор</span></div>
            <section class="page-heading compact-heading editor-heading">
                <div><p class="eyebrow" id="editorEyebrow">Семейная запись</p><h1 id="editorTitle">Редактор человека</h1></div>
                <div class="editor-top-actions"><button class="button danger-button" id="editorDelete" type="button" hidden>Удалить</button><a class="button ghost button-link" href="<?= htmlspecialchars($treeUrl('/people')) ?>">Отмена</a><button class="button primary" form="editorForm" type="submit">Сохранить</button></div>
            </section>
            <form id="editorForm" class="editor-layout">
                <aside class="surface photo-editor">
                    <div class="photo-preview accent-sage" id="photoPreview"><span>ФВ</span></div>
                    <label class="button ghost upload-button">Загрузить фото<input id="photoInput" name="photo" type="file" accept="image/jpeg,image/png,image/webp"></label>
                    <small>JPG, PNG или WebP, до 5 МБ. Нажмите на превью, чтобы открыть оригинал.</small>
                    <?php if ($immichGallery): ?>
                        <button class="button ghost" id="openImmichGallery" type="button">Найти фото в Immich</button>
                    <?php endif; ?>
                    <div class="completion-box"><span>Заполненность профиля</span><strong id="editorCompletion">0%</strong><i><b id="editorCompletionBar"></b></i></div>
                    <div class="person-transfer-actions">
                        <button class="button ghost" id="editorPersonExport" type="button" data-person-export hidden>Экспорт JSON</button>
                        <button class="button ghost" id="editorPersonImport" type="button" data-person-import>Импорт JSON</button>
                    </div>
                </aside>
                <div class="editor-main">
                    <section class="surface form-section person-ai-panel" aria-label="Заполнение через ИИ" data-ai-enabled="<?= $aiEnabled ? '1' : '0' ?>">
                        <button class="button ghost" id="fillPersonWithAi" type="button"<?= $aiEnabled ? '' : ' disabled' ?>>Заполнить пустые поля через ИИ</button>
                        <?php if ($aiEnabled): ?>
                            <p class="person-identity-hint">Нажмите <kbd>Ctrl+G</kbd> в поле, чтобы заполнить его по открытым источникам.</p>
                            <?php if (!AiSettings::openAiSearch($editorAiConfig)): ?>
                                <label class="person-ai-source">Статья Википедии <small>необязательно</small>
                                    <input id="personAiSource" inputmode="url" maxlength="2048" placeholder="https://ru.wikipedia.org/wiki/…">
                                </label>
                            <?php endif; ?>
                            <p class="person-ai-status" id="personAiStatus" role="status" aria-live="polite"></p>
                            <ul class="person-ai-sources" id="personAiSources" aria-label="Источники"></ul>
                        <?php else: ?>
                            <p class="person-identity-hint">Для заполнения полей подключите API ИИ в разделе «Настройки».</p>
                        <?php endif; ?>
                    </section>
                    <section class="surface form-section">
                        <div class="section-title"><div><p class="eyebrow">Основное</p><h2>Личные данные</h2></div></div>
                        <div class="form-grid">
                            <label>Фамилия<input name="last_name" required maxlength="80" placeholder="Волков"></label>
                            <label>Имя<input name="first_name" required maxlength="80" placeholder="Александр"></label>
                            <label>Отчество<input name="patronymic" maxlength="80" placeholder="Сергеевич"></label>
                            <label>Фамилия до брака<input name="maiden_name" maxlength="80" placeholder="Необязательно"></label>
                            <label>Пол<select name="gender"><option value="male">Мужской</option><option value="female">Женский</option><option value="other">Не указывать</option></select></label>
                            <label class="wide">Дата рождения
                                <div class="date-parts" data-date="birth">
                                    <input name="birth_day" type="number" min="1" max="31" inputmode="numeric" placeholder="День" aria-label="День рождения">
                                    <select name="birth_month" aria-label="Месяц рождения">
                                        <option value="">Месяц неизвестен</option>
                                        <option value="01">Январь</option><option value="02">Февраль</option><option value="03">Март</option>
                                        <option value="04">Апрель</option><option value="05">Май</option><option value="06">Июнь</option>
                                        <option value="07">Июль</option><option value="08">Август</option><option value="09">Сентябрь</option>
                                        <option value="10">Октябрь</option><option value="11">Ноябрь</option><option value="12">Декабрь</option>
                                    </select>
                                    <input name="birth_year" type="number" min="1000" max="9999" inputmode="numeric" placeholder="Год" aria-label="Год рождения">
                                </div>
                                <small>Можно указать только год или год и месяц</small>
                            </label>
                            <div class="wide death-editor">
                                <label class="checkbox-label"><input name="is_deceased" type="checkbox" value="1"><span>Человек умер</span></label>
                                <label id="deathDateField">Дата смерти
                                    <div class="date-parts" data-date="death">
                                        <input name="death_day" type="number" min="1" max="31" inputmode="numeric" placeholder="День" aria-label="День смерти">
                                        <select name="death_month" aria-label="Месяц смерти">
                                            <option value="">Месяц неизвестен</option>
                                            <option value="01">Январь</option><option value="02">Февраль</option><option value="03">Март</option>
                                            <option value="04">Апрель</option><option value="05">Май</option><option value="06">Июнь</option>
                                            <option value="07">Июль</option><option value="08">Август</option><option value="09">Сентябрь</option>
                                            <option value="10">Октябрь</option><option value="11">Ноябрь</option><option value="12">Декабрь</option>
                                        </select>
                                        <input name="death_year" type="number" min="1000" max="9999" inputmode="numeric" placeholder="Год" aria-label="Год смерти">
                                    </div>
                                    <small>Можно оставить всю дату или её часть неизвестной</small>
                                </label>
                            </div>
                            <label class="wide">Место рождения<input name="birth_place" maxlength="120" placeholder="Город, страна"></label>
                            <label class="wide death-dependent" id="deathPlaceField">Место смерти<input name="death_place" maxlength="120" placeholder="Город, страна или точное место"></label>
                            <label class="wide death-dependent" id="burialPlaceField">Место захоронения<input name="burial_place" maxlength="120" placeholder="Кладбище, населённый пункт"></label>
                            <label class="wide">Занятие<input name="occupation" maxlength="120" placeholder="Профессия или призвание"></label>
                            <label class="wide">Короткая история<textarea name="bio" rows="4" maxlength="500" placeholder="Что важно сохранить в семейной памяти?"></textarea></label>
                        </div>
                        <div class="palette" aria-label="Цвет карточки">
                            <span>Цвет карточки</span>
                            <label><input type="radio" name="accent" value="sage" checked><i class="sage"></i></label>
                            <label><input type="radio" name="accent" value="rose"><i class="rose"></i></label>
                            <label><input type="radio" name="accent" value="amber"><i class="amber"></i></label>
                            <label><input type="radio" name="accent" value="blue"><i class="blue"></i></label>
                            <label><input type="radio" name="accent" value="lavender"><i class="lavender"></i></label>
                        </div>
                    </section>
                    <section class="surface form-section person-identity-section" aria-labelledby="personIdentityHeading">
                        <div class="section-title"><h2 id="personIdentityHeading">Имена и титулы</h2></div>
                        <p class="person-identity-hint" id="personIdentityDraftHint" hidden>Эти записи сохранятся вместе с человеком.</p>
                        <div class="person-identity-group">
                            <div class="person-identity-head">
                                <h3>Альтернативные имена</h3>
                                <button class="button ghost" type="button" data-add-identity="alternate_names">Добавить имя</button>
                            </div>
                            <p class="person-identity-hint" id="alternateNamesEmpty">Добавленных имён пока нет.</p>
                            <ul id="editorAlternateNames" class="person-identity-list" aria-label="Альтернативные имена"></ul>
                        </div>
                        <div class="person-identity-group">
                            <div class="person-identity-head">
                                <h3>Титулы</h3>
                                <button class="button ghost" type="button" data-add-identity="titles">Добавить титул</button>
                            </div>
                            <p class="person-identity-hint" id="personTitlesEmpty">Добавленных титулов пока нет.</p>
                            <ul id="editorPersonTitles" class="person-identity-list" aria-label="Титулы"></ul>
                        </div>
                    </section>
                    <section class="surface form-section">
                        <div class="section-title"><div><p class="eyebrow">Родственные связи</p><h2>Семья</h2></div><span class="muted">Выберите существующие записи</span></div>
                        <div class="relation-grid">
                            <label>Отец<select name="father_id"><option value="">Не выбран</option></select><small>В списке показаны мужчины</small></label>
                            <label>Мать<select name="mother_id"><option value="">Не выбрана</option></select><small>В списке показаны женщины</small></label>
                            <label class="wide">Дети<select name="child_ids" multiple size="6"></select><small>Можно указать всех детей</small></label>
                            <label class="wide">Супруг или супруга (можно несколько)
                                <select name="spouse_ids" multiple size="5"></select>
                                <small>Выберите всех людей, с которыми состоял человек в браке. Ctrl или ⌘ — для выбора нескольких.</small>
                            </label>
                        </div>
                    </section>
                    <p class="form-error" id="editorError"></p>
                </div>
            </form>
        </main>
    <?php elseif ($route === 'tree'): ?>
        <main class="tree-page">
            <section class="tree-section" aria-label="Семейное древо">
                <div class="tree-toolbar">
                    <div><span class="live-dot"></span><strong id="personCount">0 человек</strong><span class="muted">в семейном архиве</span></div>
                    <div class="tree-toolbar-actions">
                        <?php if ($canEditTree): ?><button class="tree-edit-layout" id="freeLayoutEdit" type="button" aria-pressed="false" hidden>Редактировать</button><?php endif; ?>
                        <button class="tree-settings-button" id="treeSettingsButton" type="button" aria-label="Настройка дерева" title="Настройка дерева">⚙</button>
                        <span class="tree-setting-summary" id="treeMainBranch" hidden></span>
                        <span class="tree-setting-summary head" id="treeFamilyHead" hidden></span>
                        <button class="tree-focus-reset" id="resetFocusedTree" type="button" hidden>Сбросить</button>
                        <div class="view-controls" aria-label="Управление масштабом">
                            <button id="zoomOut" type="button" aria-label="Уменьшить">−</button><output id="zoomValue">100%</output><button id="zoomIn" type="button" aria-label="Увеличить">＋</button><button id="resetView" type="button" aria-label="Показать всё">⌂</button>
                        </div>
                    </div>
                </div>
                <div class="tree-viewport" id="treeViewport">
                    <div class="tree-stage" id="treeStage"><canvas id="connectors" aria-hidden="true"></canvas><div id="treeRows"></div></div>
                    <div class="loading" id="loading"><span></span><span></span><span></span><p>Восстанавливаем семейную историю…</p></div>
                </div>
            </section>
        </main>
    <?php elseif ($route === 'change-password'): ?>
        <main class="page-shell password-page">
            <section class="page-heading compact-heading">
                <div><p class="eyebrow">Безопасность</p><h1>Сменить пароль</h1></div>
            </section>
            <section class="surface password-panel">
                <form class="password-form" method="post" action="<?= htmlspecialchars($treeUrl('/change-password')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <label>Текущий пароль
                        <input type="password" name="current_password" required autocomplete="current-password">
                    </label>
                    <label>Новый пароль
                        <input type="password" name="new_password" required minlength="10" maxlength="200" autocomplete="new-password">
                        <small>Не менее 10 символов</small>
                    </label>
                    <label>Повторите новый пароль
                        <input type="password" name="new_password_confirmation" required minlength="10" maxlength="200" autocomplete="new-password">
                    </label>
                    <p class="password-message error" role="alert"><?= htmlspecialchars($passwordChangeError, ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="password-message success" role="status"><?= htmlspecialchars($passwordChangeSuccess, ENT_QUOTES, 'UTF-8') ?></p>
                    <button class="button primary" type="submit">Сохранить новый пароль</button>
                </form>
            </section>
        </main>
    <?php elseif ($route === 'immich'): ?>
        <main class="page-shell password-page">
            <section class="page-heading compact-heading"><h1>Подключение Immich</h1></section>
            <section class="surface password-panel">
                <?php if ($auth->isAdmin() || $immichConfig['url'] !== ''): ?>
                    <form class="password-form" method="post" action="<?= htmlspecialchars($treeUrl('/immich')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken()) ?>">
                        <?php if ($auth->isAdmin()): ?>
                            <label>Адрес сервера Immich
                                <input type="url" name="immich_url" maxlength="2048" value="<?= htmlspecialchars($immichConfig['url']) ?>" placeholder="https://photos.example.org">
                                <small>Этот адрес используется всеми аккаунтами GenTree.</small>
                            </label>
                        <?php else: ?>
                            <input type="hidden" name="immich_url" value="<?= htmlspecialchars($immichConfig['url']) ?>">
                            <p><?= htmlspecialchars($immichConfig['url']) ?></p>
                        <?php endif; ?>
                        <label>Ваш ключ API Immich
                            <input type="password" name="immich_api_key" maxlength="512" autocomplete="new-password" placeholder="<?= $immichConfig['key'] !== '' ? 'Ключ сохранён' : 'Вставьте ключ из Immich' ?>">
                            <small>Создайте ключ в настройках аккаунта Immich с правами person.read, asset.read и asset.view.</small>
                        </label>
                        <?php if ($immichConfig['key'] !== ''): ?>
                            <label class="ai-remove-key"><input type="checkbox" name="immich_remove_key" value="1"> Удалить мой ключ</label>
                        <?php endif; ?>
                        <p class="password-message error" role="alert"><?= htmlspecialchars($immichError) ?></p>
                        <?php if (isset($_GET['saved']) && $immichError === ''): ?>
                            <p class="password-message success" role="status">Настройки Immich сохранены.</p>
                        <?php endif; ?>
                        <button class="button primary" type="submit">Сохранить</button>
                    </form>
                <?php else: ?>
                    <p>Администратор ещё не указал адрес сервера Immich.</p>
                <?php endif; ?>
            </section>
        </main>
    <?php elseif ($route === 'settings'): ?>
        <?php
            $accounts = $accountRepository->all($accountTreeId);
            $settingsTreeData = $accountTreeId !== null ? $repository->tree() : null;
            $peopleForAccounts = $settingsTreeData['people'] ?? [];
            $archiveDefaults = $settingsTreeData['settings'] ?? null;
            $settingsUrl = htmlspecialchars($treeUrl('/settings'));
            $alatheaConfig = $accountRepository->alatheaSettings();
            $alatheaCallback = alatheaCallbackUrl();
            $aiConfig = $aiSettings->load();
            $aiTabs = ['custom' => 'Свой ИИ', 'chatgpt' => 'ChatGPT'];
            $requestedAiTab = $_GET['ai_tab'] ?? null;
            $aiTab = is_string($requestedAiTab) && isset($aiTabs[$requestedAiTab]) ? $requestedAiTab : $aiConfig['provider'];
            $aiTabUrl = static fn (string $tab): string => htmlspecialchars($treeUrl('/settings?ai_tab=' . $tab) . '#ai-settings');
            $chatgpt = $aiConfig['chatgpt'];
            $savingAi = $method === 'POST' && ($_POST['action'] ?? '') === 'update_ai';
            $savedAi = $accountSuccess === 'Настройки ИИ сохранены.';
            $roleLabels = ['admin' => 'Администратор', 'editor' => 'Редактор', 'reader' => 'Читатель'];
            $personOptions = static function (?int $selectedId) use ($peopleForAccounts): string {
                $html = '<option value="">Не привязан</option>';
                foreach ($peopleForAccounts as $person) {
                    $id = (int) $person['id'];
                    $name = trim($person['last_name'] . ' ' . $person['first_name'] . ' ' . $person['patronymic']);
                    $selected = $selectedId === $id ? ' selected' : '';
                    $html .= '<option value="' . $id . '"' . $selected . '>'
                        . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</option>';
                }
                return $html;
            };
        ?>
        <main class="page-shell accounts-page settings-page">
            <section class="page-heading compact-heading">
                <div><p class="eyebrow">Администрирование</p><h1>Настройки</h1></div>
                <p class="heading-copy">Настройте исходный вид дерева и управляйте доступом пользователей.</p>
            </section>
            <?php if ($accountError !== '' && !$savingAi): ?><p class="account-notice error" role="alert"><?= htmlspecialchars($accountError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($accountSuccess !== '' && !$savedAi): ?><p class="account-notice success" role="status"><?= htmlspecialchars($accountSuccess, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <section class="surface alathea-settings">
                <div class="section-title"><div><p class="eyebrow">Внешняя авторизация</p><h2>Вход через Alathea</h2></div><span class="oauth-status<?= $alatheaConfig['enabled'] ? ' enabled' : '' ?>"><?= $alatheaConfig['enabled'] ? 'Подключено' : 'Не настроено' ?></span></div>
                <form class="alathea-settings-form" method="post" action="<?= $settingsUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="update_alathea">
                    <label>ClientID
                        <input name="alathea_client_id" maxlength="255" value="<?= htmlspecialchars($alatheaConfig['client_id'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="off">
                    </label>
                    <label>ClientSecret
                        <input type="password" name="alathea_client_secret" maxlength="1000" placeholder="<?= $alatheaConfig['secret_configured'] ? 'Секрет сохранён — оставьте пустым без изменений' : 'Введите ClientSecret' ?>" autocomplete="new-password">
                    </label>
                    <label class="oauth-callback">Callback
                        <input value="<?= htmlspecialchars($alatheaCallback, ENT_QUOTES, 'UTF-8') ?>" readonly>
                    </label>
                    <button class="button primary" type="submit">Сохранить</button>
                </form>
                <p class="oauth-help">Новые пользователи Alathea создаются автоматически с ролью «Читатель». Чтобы отключить внешний вход, очистите ClientID.</p>
            </section>
            <section class="surface alathea-settings" id="ai-settings">
                <div class="section-title">
                    <h2>ИИ для заполнения карточек</h2>
                    <span class="oauth-status<?= AiSettings::enabled($aiConfig) ? ' enabled' : '' ?>"><?= AiSettings::enabled($aiConfig) ? 'Используется ' . $aiTabs[$aiConfig['provider']] : 'Не настроен' ?></span>
                </div>
                <nav class="ai-settings-tabs" aria-label="Режим ИИ">
                    <?php foreach ($aiTabs as $tab => $label): ?>
                        <a href="<?= $aiTabUrl($tab) ?>"<?= $tab === $aiTab ? ' aria-current="page"' : '' ?>><?= $label ?></a>
                    <?php endforeach; ?>
                </nav>
                <form class="alathea-settings-form ai-settings-form" method="post" action="<?= $aiTabUrl($aiTab) ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="update_ai">
                    <input type="hidden" name="ai_provider" value="<?= $aiTab ?>">
                    <?php if ($aiTab === 'custom'): ?>
                        <label>Адрес OpenAI-совместимого API
                            <input name="ai_endpoint" type="url" maxlength="2048" value="<?= htmlspecialchars($aiConfig['ai_endpoint']) ?>" placeholder="http://127.0.0.1:11434/v1" autocomplete="off">
                        </label>
                        <label>Название модели
                            <input name="ai_model" maxlength="200" value="<?= htmlspecialchars($aiConfig['ai_model']) ?>" placeholder="qwen3.5:4b" autocomplete="off">
                        </label>
                        <label>Ключ API
                            <input name="ai_api_key" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= $aiConfig['ai_api_key'] !== '' ? 'Ключ сохранён' : 'Для Ollama можно оставить пустым' ?>">
                        </label>
                        <label>Адрес SearXNG <small>необязательно</small>
                            <input name="ai_search_url" type="url" maxlength="2048" value="<?= htmlspecialchars($aiConfig['ai_search_url']) ?>" placeholder="https://search.example.org" autocomplete="off">
                        </label>
                        <?php if ($aiConfig['ai_api_key'] !== ''): ?>
                            <label class="ai-remove-key"><input type="checkbox" name="ai_remove_key" value="1"> Удалить сохранённый ключ</label>
                        <?php endif; ?>
                    <?php else: ?>
                        <label>Модель OpenAI
                            <input name="chatgpt_model" maxlength="200" value="<?= htmlspecialchars($chatgpt['model']) ?>" autocomplete="off" required>
                        </label>
                        <label>Ключ OpenAI API
                            <input name="chatgpt_api_key" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= $chatgpt['api_key'] !== '' ? 'Ключ сохранён' : 'Вставьте ключ проекта OpenAI' ?>">
                        </label>
                        <div class="ai-model-picker ai-settings-wide">
                            <button class="button ghost" id="loadChatGptModels" type="button" disabled>Загрузить модели OpenAI</button>
                            <label id="chatGptModelOptions" hidden>Модели проекта OpenAI
                                <select id="chatGptModelList"></select>
                                <small>Выберите модель, которая поддерживает Responses API и выбранные инструменты.</small>
                            </label>
                            <p class="person-ai-status ai-settings-wide" id="chatGptModelsStatus" role="status"></p>
                        </div>
                        <?php if ($chatgpt['api_key'] !== ''): ?>
                            <label class="ai-remove-key ai-settings-wide"><input type="checkbox" name="chatgpt_remove_key" value="1"> Удалить сохранённый ключ</label>
                        <?php endif; ?>
                        <fieldset class="ai-settings-group ai-settings-wide">
                            <legend>Навыки</legend>
                            <label>Дополнительные инструкции
                                <textarea name="chatgpt_instructions" rows="3" maxlength="<?= ChatGptSettings::MAX_INSTRUCTIONS ?>" placeholder="Например, отдавайте предпочтение архивам и первичным источникам."><?= htmlspecialchars($chatgpt['instructions']) ?></textarea>
                            </label>
                            <label>Идентификаторы навыков OpenAI
                                <textarea name="chatgpt_skills" rows="3" maxlength="2560" spellcheck="false" placeholder="ID или ID@версия"><?= htmlspecialchars(implode("\n", $chatgpt['skills'])) ?></textarea>
                                <small>До 10 навыков из проекта API, по одному на строку.</small>
                            </label>
                        </fieldset>
                        <fieldset class="ai-settings-group ai-settings-wide">
                            <legend>Функции</legend>
                            <label class="ai-remove-key"><input type="checkbox" name="chatgpt_web_search" value="1"<?= $chatgpt['web_search'] ? ' checked' : '' ?>> Веб-поиск OpenAI</label>
                            <label class="ai-remove-key"><input type="checkbox" name="chatgpt_external_web_access" value="1"<?= $chatgpt['external_web_access'] ? ' checked' : '' ?>> Доступ к актуальным веб-страницам</label>
                            <p class="oauth-help ai-settings-wide">Без веб-поиска OpenAI GenTree передаёт модели материалы Википедии. При отключённом доступе к актуальным страницам веб-поиск OpenAI использует индекс.</p>
                        </fieldset>
                        <fieldset class="ai-settings-group ai-settings-wide">
                            <legend>Ограничения</legend>
                            <label>Разрешённые домены
                                <textarea name="chatgpt_allowed_domains" rows="2" maxlength="25600" spellcheck="false" placeholder="Отсутствие списка разрешает любые домены"><?= htmlspecialchars(implode("\n", $chatgpt['allowed_domains'])) ?></textarea>
                            </label>
                            <label>Исключённые домены
                                <textarea name="chatgpt_blocked_domains" rows="2" maxlength="25600" spellcheck="false" placeholder="По одному домену на строку"><?= htmlspecialchars(implode("\n", $chatgpt['blocked_domains'])) ?></textarea>
                            </label>
                            <label>Объём материалов поиска
                                <select name="chatgpt_search_context_size">
                                    <?php foreach (ChatGptSettings::SEARCH_SIZES as $value => $label): ?>
                                        <option value="<?= $value ?>"<?= $value === $chatgpt['search_context_size'] ? ' selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Уровень рассуждения
                                <select name="chatgpt_reasoning_effort">
                                    <?php foreach (ChatGptSettings::EFFORTS as $value => $label): ?>
                                        <option value="<?= $value ?>"<?= $value === $chatgpt['reasoning_effort'] ? ' selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Максимум вызовов инструментов
                                <input name="chatgpt_max_tool_calls" type="number" min="1" max="<?= ChatGptSettings::MAX_TOOL_CALLS ?>" value="<?= $chatgpt['max_tool_calls'] ?>" required>
                            </label>
                            <label>Максимум токенов ответа
                                <input name="chatgpt_max_output_tokens" type="number" min="<?= ChatGptSettings::MIN_OUTPUT_TOKENS ?>" max="<?= ChatGptSettings::MAX_OUTPUT_TOKENS ?>" value="<?= $chatgpt['max_output_tokens'] ?>" required>
                            </label>
                        </fieldset>
                    <?php endif; ?>
                    <?php if ($savingAi && $accountError !== ''): ?>
                        <p class="form-error ai-settings-wide" role="alert"><?= htmlspecialchars($accountError) ?></p>
                    <?php elseif ($savedAi): ?>
                        <p class="password-message success ai-settings-wide" role="status"><?= $accountSuccess ?></p>
                    <?php endif; ?>
                    <button class="button primary" type="submit">Сохранить и использовать</button>
                </form>
                <?php if ($aiTab === 'custom'): ?>
                    <p class="oauth-help">По умолчанию GenTree ищет в Википедии. Для поиска по другим сайтам укажите сервер SearXNG с поддержкой JSON.</p>
                <?php endif; ?>
            </section>
            <?php if ($archiveDefaults !== null): ?>
            <section class="surface archive-defaults">
                <div class="section-title"><div><p class="eyebrow">Для новых пользователей</p><h2>Вид дерева по умолчанию</h2></div></div>
                <form class="default-tree-form" method="post" action="<?= $settingsUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="update_defaults">
                    <label>Режим отображения
                        <select name="default_tree_view_mode">
                            <option value="compact"<?= $archiveDefaults['default_tree_view_mode'] === 'compact' ? ' selected' : '' ?>>Компактный</option>
                            <option value="unions"<?= $archiveDefaults['default_tree_view_mode'] === 'unions' ? ' selected' : '' ?>>По семейным союзам</option>
                            <option value="free"<?= $archiveDefaults['default_tree_view_mode'] === 'free' ? ' selected' : '' ?>>Свободный</option>
                        </select>
                    </label>
                    <label class="default-ghost-setting">
                        <input type="hidden" name="default_show_ghost_cards" value="0">
                        <input type="checkbox" name="default_show_ghost_cards" value="1"<?= (int) $archiveDefaults['default_show_ghost_cards'] === 1 ? ' checked' : '' ?>>
                        <span>Показывать призрачные карточки</span>
                    </label>
                    <label>Тип линий
                        <select name="default_tree_line_style">
                            <option value="orthogonal"<?= $archiveDefaults['default_tree_line_style'] === 'orthogonal' ? ' selected' : '' ?>>Прямоугольные</option>
                            <option value="straight"<?= $archiveDefaults['default_tree_line_style'] === 'straight' ? ' selected' : '' ?>>Прямые</option>
                        </select>
                    </label>
                    <button class="button primary" type="submit">Сохранить</button>
                </form>
            </section>
            <?php endif; ?>
            <section class="surface account-create">
                <div class="section-title"><div><p class="eyebrow">Пользователи</p><h2>Создать аккаунт</h2></div></div>
                <form class="account-form create" method="post" action="<?= $settingsUrl ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="create">
                    <label>Имя пользователя<input name="username" required minlength="3" maxlength="50" autocomplete="off"></label>
                    <label>Пароль<input type="password" name="password" required minlength="10" maxlength="200" autocomplete="new-password"></label>
                    <label>Роль<select name="role"><option value="reader">Читатель</option><option value="editor">Редактор</option><option value="admin">Администратор</option></select></label>
                    <?php if ($accountTreeId !== null): ?><label>Человек в древе<select name="person_id"><?= $personOptions(null) ?></select></label><?php endif; ?>
                    <button class="button primary" type="submit">Создать</button>
                </form>
            </section>
            <section class="accounts-list" aria-label="Существующие учётные записи">
                <?php foreach ($accounts as $account): ?>
                    <article class="surface account-card<?= (int) $account['id'] === (int) $currentAccount['id'] ? ' current' : '' ?>">
                        <form class="account-form" method="post" action="<?= $settingsUrl ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
                            <div class="account-card-head"><strong><?= htmlspecialchars($account['username'], ENT_QUOTES, 'UTF-8') ?></strong><div><?php if (!empty($account['alathea_subject'])): ?><span class="external-account">Alathea</span><?php endif; ?><?php if ((int) $account['id'] === (int) $currentAccount['id']): ?><span>Вы</span><?php endif; ?></div></div>
                            <label>Имя пользователя<input name="username" required minlength="3" maxlength="50" value="<?= htmlspecialchars($account['username'], ENT_QUOTES, 'UTF-8') ?>"></label>
                            <?php if ((int) $account['id'] === (int) $currentAccount['id']): ?>
                                <p class="account-password-hint">Свой пароль можно изменить в разделе «Пароль».</p>
                            <?php else: ?>
                                <label>Новый пароль <small>оставьте пустым, чтобы не менять</small><input type="password" name="password" minlength="10" maxlength="200" autocomplete="new-password"></label>
                            <?php endif; ?>
                            <label>Роль<select name="role"><?php foreach ($roleLabels as $value => $label): ?><option value="<?= $value ?>"<?= $account['role'] === $value ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
                            <?php if ($accountTreeId !== null): ?><label>Человек в древе<select name="person_id"><?= $personOptions($account['person_id'] !== null ? (int) $account['person_id'] : null) ?></select></label><?php endif; ?>
                            <div class="account-actions"><button class="button ghost" type="submit">Сохранить</button></div>
                        </form>
                        <?php if ((int) $account['id'] !== (int) $currentAccount['id']): ?>
                            <form method="post" action="<?= $settingsUrl ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
                                <button class="account-delete" type="submit">Удалить аккаунт</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        </main>
    <?php elseif ($route === 'forbidden'): ?>
        <main class="page-shell not-found"><span>403</span><h1>Недостаточно прав</h1><p>У вашей учётной записи нет доступа к этой странице.</p><a class="button primary button-link" href="<?= htmlspecialchars($treeUrl('/')) ?>">На главную</a></main>
    <?php else: ?>
        <main class="page-shell not-found"><span>404</span><h1>Эта ветвь не найдена</h1><p>Возможно, страница была перемещена.</p><a class="button primary button-link" href="/">Вернуться на главную</a></main>
    <?php endif; ?>

    <dialog id="treeAccessDialog" class="tree-settings-dialog tree-access-dialog" aria-labelledby="treeAccessTitle">
        <form id="treeAccessForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($auth->csrfToken()) ?>">
            <div class="dialog-head">
                <h2 id="treeAccessTitle">Создать дерево</h2>
                <button class="icon-button" type="button" data-close-tree-access aria-label="Закрыть">×</button>
            </div>
            <div class="form-grid">
                <label class="wide">Название дерева
                    <input name="name" maxlength="100" required autofocus>
                </label>
                <label>Видимость
                    <select name="visibility">
                        <option value="private">Приватное</option>
                        <option value="public">Публичное</option>
                    </select>
                </label>
                <label id="publicTreeAccessField" hidden>Общий доступ
                    <select name="public_access">
                        <option value="read">Чтение</option>
                        <option value="write">Чтение и редактирование</option>
                    </select>
                </label>
            </div>
            <fieldset class="tree-members" aria-describedby="treeMembersHint">
                <legend>Персональный доступ</legend>
                <p class="tree-settings-copy" id="treeMembersHint">Персональные права пользователя имеют приоритет над общим доступом.</p>
                <div id="treeMemberList" class="tree-member-list"></div>
                <button class="button ghost" type="button" id="addTreeMember">Добавить пользователя</button>
                <p class="tree-settings-copy" id="treeMembersEmpty" hidden>Других пользователей пока нет.</p>
            </fieldset>
            <p class="form-error" id="treeAccessError" role="alert"></p>
            <div class="dialog-actions tree-access-actions">
                <?php if ($activeTree['can_manage']): ?>
                    <button class="button ghost tree-delete-action" id="deleteTree" type="button" hidden>Удалить дерево</button>
                <?php endif; ?>
                <button class="button ghost" type="button" data-close-tree-access>Отмена</button>
                <button class="button primary" id="saveTreeAccess" type="submit">Создать</button>
            </div>
        </form>
        <template id="treeMemberRow">
            <div class="tree-member-row">
                <label>Пользователь<select name="member_id" required><option value="">Выберите пользователя</option></select></label>
                <label>Доступ<select name="member_access"><option value="read">Чтение</option><option value="write">Чтение и редактирование</option></select></label>
                <button class="icon-button" type="button" aria-label="Убрать персональный доступ">×</button>
            </div>
        </template>
    </dialog>

    <?php if ($activeTree['can_manage']): ?>
        <dialog id="confirmTreeDelete" class="confirm-dialog" aria-labelledby="confirmTreeDeleteTitle" aria-describedby="confirmTreeDeleteText">
            <div class="confirm-icon" aria-hidden="true">!</div>
            <h2 id="confirmTreeDeleteTitle">Удалить дерево?</h2>
            <p id="confirmTreeDeleteText"></p>
            <p class="form-error" id="confirmTreeDeleteError" role="alert" hidden></p>
            <div class="dialog-actions">
                <button class="button ghost" id="cancelTreeDelete" type="button" autofocus>Отмена</button>
                <button class="button danger-button" id="applyTreeDelete" type="button">Удалить дерево</button>
            </div>
        </dialog>
    <?php endif; ?>

    <dialog id="confirmDialog" class="confirm-dialog">
        <div class="confirm-icon">!</div><h2>Удалить запись?</h2><p id="confirmText"></p>
        <div class="dialog-actions"><button class="button ghost" id="cancelDelete" type="button">Отмена</button><button class="button danger-button" id="confirmDelete" type="button">Удалить</button></div>
    </dialog>
    <dialog id="parentChooserDialog" class="parent-chooser-dialog">
        <div class="dialog-head">
            <div><p class="eyebrow" id="parentChooserEyebrow">Родственная связь</p><h2 id="parentChooserTitle">Указать родителя</h2></div>
            <button class="icon-button" id="closeParentChooser" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="chooser-copy" id="parentChooserCopy"></p>
        <label class="chooser-field">Выберите человека
            <select id="parentCandidateSelect"></select>
        </label>
        <p class="form-error" id="parentChooserError"></p>
        <div class="dialog-actions chooser-actions">
            <button class="button ghost" id="addNewParent" type="button">＋ Добавить нового</button>
            <button class="button primary" id="chooseExistingParent" type="button">Выбрать родителя</button>
        </div>
    </dialog>
    <dialog id="spouseChooserDialog" class="parent-chooser-dialog spouse-chooser-dialog">
        <div class="dialog-head">
            <div><p class="eyebrow">Семейный союз</p><h2 id="spouseChooserTitle">Указать супруга</h2></div>
            <button class="icon-button" id="closeSpouseChooser" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="chooser-copy" id="spouseChooserCopy"></p>
        <label class="chooser-field">Выберите человека
            <select id="spouseCandidateSelect"></select>
        </label>
        <p class="form-error" id="spouseChooserError"></p>
        <div class="dialog-actions chooser-actions">
            <button class="button ghost" id="addNewSpouse" type="button">＋ Добавить нового</button>
            <button class="button primary" id="chooseExistingSpouse" type="button">Выбрать</button>
        </div>
    </dialog>
    <dialog id="siblingChooserDialog" class="parent-chooser-dialog sibling-chooser-dialog">
        <div class="dialog-head">
            <div><p class="eyebrow">Родственная связь</p><h2 id="siblingChooserTitle">Добавить брата или сестру</h2></div>
            <button class="icon-button" id="closeSiblingChooser" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="chooser-copy" id="siblingChooserCopy"></p>
        <label class="chooser-field" id="siblingParentField">Общие родители
            <select id="siblingParentSelect"></select>
        </label>
        <div class="sibling-missing-actions" id="siblingMissingActions" hidden>
            <button class="button ghost" data-parent-role="father" type="button">Указать отца</button>
            <button class="button ghost" data-parent-role="mother" type="button">Указать мать</button>
        </div>
        <div class="dialog-actions">
            <button class="button ghost" id="cancelSiblingChooser" type="button">Отмена</button>
            <button class="button primary" id="continueSibling" type="button">Продолжить</button>
        </div>
    </dialog>
    <dialog id="photoCropDialog" class="photo-crop-dialog">
        <div class="dialog-head">
            <div><p class="eyebrow">Фотография</p><h2>Выберите кадр</h2></div>
            <button class="icon-button" id="closePhotoCrop" type="button" aria-label="Закрыть">×</button>
        </div>
        <p class="crop-copy">Перетаскивайте изображение внутри рамки и настройте масштаб.</p>
        <div class="crop-canvas-wrap"><canvas id="photoCropCanvas" width="400" height="500"></canvas></div>
        <label class="crop-zoom">Масштаб<input id="photoCropZoom" type="range" min="1" max="3" value="1" step="0.01"></label>
        <div class="dialog-actions">
            <button class="button ghost" id="cancelPhotoCrop" type="button">Отмена</button>
            <button class="button primary" id="applyPhotoCrop" type="button">Применить</button>
        </div>
    </dialog>
    <dialog id="photoLightbox" class="photo-lightbox">
        <button class="lightbox-close" id="closePhotoLightbox" type="button" aria-label="Закрыть">×</button>
        <img id="fullPhoto" alt="Полная фотография">
    </dialog>
    <?php if ($immichGallery): ?>
        <dialog id="immichGallery" class="tree-settings-dialog immich-gallery" aria-labelledby="immichGalleryTitle">
            <div class="dialog-head">
                <h2 id="immichGalleryTitle">Фотографии в Immich</h2>
                <button class="icon-button" id="closeImmichGallery" type="button" aria-label="Закрыть">×</button>
            </div>
            <form id="immichSearch" class="immich-search">
                <label>Имя в Immich <input type="search" name="name" maxlength="200" required autofocus></label>
                <button class="button primary" type="submit">Найти</button>
            </form>
            <button class="button ghost" id="immichBack" type="button" hidden></button>
            <p id="immichStatus" class="immich-status" role="status"></p>
            <div id="immichPeople" class="immich-grid" hidden></div>
            <div id="immichPhotos" class="immich-grid" hidden></div>
            <button class="button ghost" id="immichMore" type="button" hidden>Показать ещё</button>
            <div id="immichPreview" class="immich-preview" hidden>
                <img alt="Фото из Immich">
                <?php if ($route === 'editor'): ?>
                    <button class="button primary" id="useImmichPhoto" type="button">Использовать в карточке</button>
                <?php endif; ?>
            </div>
        </dialog>
        <script src="/assets/immich.js?v=<?= (int) filemtime(__DIR__ . '/assets/immich.js') ?>" defer></script>
    <?php endif; ?>
    <?php if (in_array($route, ['people', 'editor'], true)): ?>
        <dialog id="personExportDialog" class="tree-settings-dialog person-transfer-dialog" aria-labelledby="personExportHeading">
            <div class="dialog-head">
                <h2 id="personExportHeading">Экспорт JSON</h2>
                <form method="dialog"><button class="icon-button" aria-label="Закрыть">×</button></form>
            </div>
            <p class="tree-settings-copy" id="personExportName"></p>
            <textarea id="personExportText" class="person-transfer-text" aria-label="JSON человека" rows="12" readonly spellcheck="false"></textarea>
            <div class="dialog-actions">
                <p class="person-transfer-status" id="personExportStatus" role="status"></p>
                <button class="button primary" id="copyPersonJson" type="button" autofocus>Скопировать JSON</button>
            </div>
        </dialog>
    <?php endif; ?>
    <?php if ($canEditTree && in_array($route, ['people', 'editor'], true)): ?>
        <dialog id="personImportDialog" class="tree-settings-dialog person-transfer-dialog" aria-labelledby="personImportHeading" aria-describedby="personImportSummary">
            <form id="personImportForm" data-max-bytes="<?= PersonTransfer::MAX_JSON_BYTES ?>">
                <div class="dialog-head">
                    <h2 id="personImportHeading">Импорт человека</h2>
                    <button class="icon-button" type="button" data-close-person-import aria-label="Закрыть">×</button>
                </div>
                <p class="tree-settings-copy" id="personImportSummary"></p>
                <div class="form-grid">
                    <label class="wide">JSON человека
                        <textarea class="person-transfer-text" name="person_json" rows="9" spellcheck="false" required autofocus></textarea>
                    </label>
                </div>
                <div class="person-transfer-prompt">
                    <button class="button ghost" type="button" id="copyPersonPrompt">Скопировать запрос для ИИ</button>
                    <p class="person-transfer-status" id="personPromptStatus" role="status"></p>
                    <textarea id="personPromptText" class="person-transfer-text" aria-label="Запрос для ИИ" rows="5" readonly spellcheck="false" hidden></textarea>
                </div>
                <p class="form-error" id="personImportError" role="alert" hidden></p>
                <div class="dialog-actions">
                    <button class="button ghost" type="button" data-close-person-import>Отмена</button>
                    <button class="button primary" id="personImportSubmit" type="submit">Импортировать</button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if ($route === 'editor'): ?>
        <dialog id="personIdentityEdit" class="tree-settings-dialog person-identity-dialog" aria-labelledby="personIdentityEditHeading">
            <form id="personIdentityForm">
                <div class="dialog-head">
                    <h2 id="personIdentityEditHeading">Добавить титул</h2>
                    <button class="icon-button" type="button" data-close-identity-edit aria-label="Закрыть">×</button>
                </div>
                <div class="form-grid">
                    <label class="wide"><span id="identityNameLabel">Название титула</span>
                        <input name="name" maxlength="160" required autofocus>
                    </label>
                </div>
                <fieldset class="form-grid person-identity-fields" id="personNameFields" aria-label="Данные имени" hidden disabled>
                    <label class="wide">Тип имени
                        <select name="kind">
                            <option value="other">Другой вариант</option>
                            <option value="original">Оригинальное написание</option>
                            <option value="nickname">Прозвище</option>
                            <option value="pseudonym">Псевдоним</option>
                            <option value="former">Прежнее имя</option>
                        </select>
                    </label>
                </fieldset>
                <fieldset class="form-grid person-identity-fields" id="personTitleFields" aria-label="Данные титула" hidden disabled>
                    <label>Дата присвоения
                        <input name="granted_on" maxlength="10" pattern="[0-9]{4}(-[0-9]{2}){0,2}" placeholder="ГГГГ-ММ-ДД" aria-describedby="titleDateHint">
                    </label>
                    <label>Дата снятия
                        <input name="revoked_on" maxlength="10" pattern="[0-9]{4}(-[0-9]{2}){0,2}" placeholder="ГГГГ-ММ-ДД" aria-describedby="titleDateHint">
                    </label>
                    <p class="wide person-identity-hint" id="titleDateHint">Можно указать только год или год и месяц.</p>
                    <label>Место присвоения<input name="grant_place" maxlength="160"></label>
                    <label>Кем присвоен<input name="granted_by" maxlength="160"></label>
                </fieldset>
                <?php if ($aiEnabled): ?>
                    <p class="person-ai-status" id="identityAiStatus" role="status" aria-live="polite"></p>
                    <ul class="person-ai-sources" id="identityAiSources" aria-label="Источники"></ul>
                <?php endif; ?>
                <p class="form-error" id="personIdentityError" role="alert" hidden></p>
                <div class="dialog-actions person-identity-actions">
                    <button class="button ghost person-identity-delete" id="deleteIdentityEntry" type="button" hidden>Удалить</button>
                    <button class="button ghost" type="button" data-close-identity-edit>Отмена</button>
                    <button class="button primary" type="submit">Сохранить</button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>
    <?php if (in_array($route, ['people', 'tree'], true)): ?>
        <dialog id="personIdentityView" class="tree-settings-dialog person-identity-dialog" aria-labelledby="personIdentityViewHeading">
            <div class="dialog-head">
                <h2 id="personIdentityViewHeading">Имена и титулы</h2>
                <form method="dialog"><button class="icon-button" aria-label="Закрыть" autofocus>×</button></form>
            </div>
            <p class="person-identity-view-name" id="personIdentityViewName"></p>
            <section class="person-identity-group" id="viewNamesGroup">
                <h3>Альтернативные имена</h3>
                <ul id="viewAlternateNames" class="person-identity-list" aria-label="Альтернативные имена"></ul>
            </section>
            <section class="person-identity-group" id="viewTitlesGroup">
                <h3>Титулы</h3>
                <ul id="viewPersonTitles" class="person-identity-list" aria-label="Титулы"></ul>
            </section>
        </dialog>
    <?php endif; ?>
    <dialog id="treeSettingsDialog" class="tree-settings-dialog">
        <form id="treeSettingsForm">
            <div class="dialog-head">
                <div><p class="eyebrow">Персональный вид</p><h2>Настройка дерева</h2></div>
                <button class="icon-button" id="closeTreeSettings" type="button" aria-label="Закрыть">×</button>
            </div>
            <p class="tree-settings-copy">Эти параметры сохраняются только для вашей учётной записи.</p>
            <div class="tree-settings-fields">
                <label>Режим отображения
                    <select id="treeViewMode">
                        <option value="compact">Компактный</option>
                        <option value="unions">По семейным союзам</option>
                        <option value="free">Свободный</option>
                    </select>
                </label>
                <label>Призрачные карточки родителей
                    <select id="treeGhostMode">
                        <option value="show">Показывать</option>
                        <option value="hide">Скрывать</option>
                    </select>
                </label>
                <label>Тип линий
                    <select id="treeLineStyle">
                        <option value="orthogonal">Прямоугольные</option>
                        <option value="straight">Прямые</option>
                    </select>
                </label>
                <label>Фамильная ветвь
                    <select id="treeSurnameFilter">
                        <option value="">Все фамилии</option>
                    </select>
                    <small>Временный фильтр — сбросится после обновления страницы.</small>
                </label>
            </div>
            <p class="form-error" id="treeSettingsError"></p>
            <div class="dialog-actions">
                <button class="button ghost" id="cancelTreeSettings" type="button">Отмена</button>
                <button class="button primary" type="submit">Сохранить</button>
            </div>
        </form>
    </dialog>
    <div class="toast" id="toast" role="status"></div>
    <?php if ($route === 'editor' && $aiEnabled): ?>
        <script src="/assets/person-ai.js?v=<?= (int) filemtime(__DIR__ . '/assets/person-ai.js') ?>" defer></script>
    <?php endif; ?>
    <?php if ($route === 'settings' && $aiTab === 'chatgpt'): ?>
        <script src="/assets/ai-settings.js?v=<?= (int) filemtime(__DIR__ . '/assets/ai-settings.js') ?>" defer></script>
    <?php endif; ?>
    <script src="/assets/app.js?v=<?= (int) filemtime(__DIR__ . '/assets/app.js') ?>" defer></script>
</body>
</html>
