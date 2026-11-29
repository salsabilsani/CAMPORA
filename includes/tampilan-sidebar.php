<?php
declare(strict_types=1);

// File ini dipanggil oleh includes/admin/sidebar.php atau includes/staff/sidebar.php.
$folderProyek = dirname(__DIR__);
$baseUrl = '/campora';
$halamanSekarang = $_SERVER['SCRIPT_NAME'] ?? '';

$escapeMenu = static function (string $nilai): string {
    return htmlspecialchars($nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
?>

<aside class="sidebar">
    <div class="sidebar-heading">
        <a class="brand" href="<?= $baseUrl ?>/index.php" aria-label="Beranda CAMPORA">
            <svg viewBox="0 0 36 32" width="32" height="29" aria-hidden="true">
                <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
                <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
            </svg>
            CAMPORA
        </a>

        <p class="role sidebar-caption"><?= $escapeMenu($judulSidebar) ?></p>
    </div>

    <nav class="nav-links sidebar-nav" aria-label="<?= $escapeMenu($judulSidebar) ?>">
        <?php foreach ($kelompokMenu as $judulGrup => $daftarMenu): ?>
            <?php
            $grupAktif = false;

            foreach (array_keys($daftarMenu) as $rute) {
                if ($halamanSekarang === $baseUrl . '/' . $rute) {
                    $grupAktif = true;
                    break;
                }
            }
            ?>

            <details class="menu-grup" <?= $grupAktif ? 'open' : '' ?>>
                <summary><?= $escapeMenu($judulGrup) ?></summary>

                <div class="menu-isi">
                    <?php foreach ($daftarMenu as $rute => $label): ?>
                        <?php
                        $url = $baseUrl . '/' . $rute;
                        $file = $folderProyek . '/' . $rute;
                        $aktif = $halamanSekarang === $url;
                        $tersedia = is_file($file) && filesize($file) > 0;
                        ?>

                        <?php if ($tersedia): ?>
                            <a
                                href="<?= $escapeMenu($url) ?>"
                                <?= $aktif ? 'aria-current="page"' : '' ?>
                            >
                                <?= $escapeMenu($label) ?>
                            </a>
                        <?php else: ?>
                            <span class="menu-belum">
                                <?= $escapeMenu($label) ?>
                                <small>Belum tersedia</small>
                            </span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endforeach; ?>

        <a href="<?= $baseUrl ?>/index.php">Beranda publik</a>
    </nav>

    <div class="sidebar-bottom logout-form">
        <form action="<?= $baseUrl ?>/auth/logout.php" method="post">
            <input
                type="hidden"
                name="token"
                value="<?= $escapeMenu($_SESSION['auth_token'] ?? '') ?>"
            >
            <button class="logout" type="submit">Keluar</button>
        </form>
    </div>
</aside>