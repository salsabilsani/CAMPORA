<?php
$camporaBaseUrl = '';
$scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';

$userPosition = strpos($scriptPath, '/user/');

if ($userPosition !== false) {
    $camporaBaseUrl = substr($scriptPath, 0, $userPosition);
}

$dashboardUrl = $camporaBaseUrl . '/user/dashboard.php';
$homeUrl = $camporaBaseUrl . '/index.php';
?>

<style>
/* Header user CAMPORA */
.u-top {
    display: flex;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;

    padding: 15px clamp(16px, 4vw, 54px);

    color: #fff8f3;
    background: linear-gradient(
        110deg,
        #142030,
        #1e3442,
        #47223e
    );

    box-shadow: 0 5px 18px #14203022;
}

.u-brand {
    color: #fff8f3;
    font-size: 20px;
    font-weight: 900;
    letter-spacing: .04em;
    text-decoration: none;
    white-space: nowrap;
}

.u-nav {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 6px;
    flex-wrap: wrap;
    margin-left: auto;
}

.u-nav a {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    padding: 9px 14px;
    border-radius: 22px;

    color: #fff8f3;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;

    transition: background .2s ease, color .2s ease;
}

.u-nav a:hover {
    background: #ffffff20;
}

@media (max-width: 560px) {
    .u-top {
        justify-content: space-between;
        padding: 13px 16px;
    }

    .u-brand {
        font-size: 18px;
    }

    .u-nav {
        margin-left: auto;
    }

    .u-nav a {
        padding: 8px 12px;
        font-size: 13px;
    }
}
</style>

<header class="u-top">
    <a class="u-brand"
       href="<?= htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8') ?>">
        CAMPORA
    </a>

    <nav class="u-nav" aria-label="Navigasi pengguna">
        <a href="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>">
            ← Dashboard
        </a>
    </nav>
</header>
