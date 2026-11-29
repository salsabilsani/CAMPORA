<?php
declare(strict_types=1);

$sidebarRoot = dirname(__DIR__, 2);
$sidebarBase = '/campora';

$sidebarHalaman = trim($_SERVER['SCRIPT_NAME'] ?? '', '/');
$sidebarAwalan = trim($sidebarBase, '/') . '/';

if (strpos($sidebarHalaman, $sidebarAwalan) === 0) {
    $sidebarHalaman = substr($sidebarHalaman, strlen($sidebarAwalan));
}

$sidebarGrup = [
    'Inventaris' => [
        'Kelola alat'    => 'admin/master/alat/index.php',
        'Kategori alat'  => 'admin/master/kategori/index.php',
        'Unit & kondisi' => 'admin/master/unit/index.php',
        'Paket sewa'     => 'admin/master/paket/index.php',
    ],
    'Penyewaan' => [
        'Persetujuan pesanan'     => 'admin/penyewaan/persetujuan/index.php',
        'Transaksi sewa'          => 'admin/penyewaan/transaksi/index.php',
        'Pengambilan alat'        => 'admin/penyewaan/pengambilan/index.php',
        'Pengembalian alat'       => 'admin/penyewaan/pengembalian/index.php',
        'Pemeriksaan alat'        => 'admin/penyewaan/pemeriksaan/index.php',
        'Kerusakan & penggantian' => 'admin/penyewaan/kerusakan/index.php',
        'Pembatalan & refund'     => 'admin/penyewaan/pembatalan/index.php',
    ],
    'Konten dan laporan' => [
        'Kelola artikel'      => 'admin/master/artikel/index.php',
        'Statistik penyewaan' => 'admin/master/statistik/index.php',
    ],
    'Administrasi' => [
        'Manajemen akun' => 'admin/master/akun/index.php',
        'Log aktivitas'  => 'admin/master/log_aktivitas/index.php',
    ],
];

$sidebarEscape = static function (string $teks): string {
    return htmlspecialchars($teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$sidebarAktif = static function (string $tujuan) use ($sidebarHalaman): bool {
    return strpos($sidebarHalaman, dirname($tujuan) . '/') === 0;
};

$sidebarDashboardAktif = $sidebarHalaman === 'admin/dashboard.php';
$sidebarToken = (string) ($_SESSION['auth_token'] ?? '');
?>

<style>
    .campora-admin-layout {
        --sidebar-lebar: 240px;
        display: grid;
        grid-template-columns: var(--sidebar-lebar) minmax(0, 1fr);
        min-height: 100vh;
        margin: 0;
    }

    .campora-admin-layout > main {
        min-width: 0;
    }

    .campora-admin-sidebar,
    .campora-admin-sidebar * {
        box-sizing: border-box;
    }

    .campora-admin-sidebar {
        position: sticky;
        top: 0;
        align-self: start;
        display: flex;
        flex-direction: column;
        height: 100vh;
        height: 100dvh;
        padding: 26px 16px 16px;
        color: #fff9f4;
        background: linear-gradient(155deg, #142131, #192d3b 70%, #422d46);
        font-family: inherit;
    }

    .ca-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 0 10px;
    }

    .ca-brand {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: inherit;
        text-decoration: none;
        font-size: 21px;
        font-weight: 800;
        letter-spacing: .04em;
    }

    .ca-brand svg {
        width: 30px;
        height: 28px;
    }

    .ca-toggle {
        display: none;
        align-items: center;
        justify-content: center;
        gap: 7px;
        min-height: 44px;
        padding: 7px 13px;
        border: 1px solid #677381;
        border-radius: 12px;
        background: transparent;
        color: inherit;
        font: inherit;
        font-weight: 650;
        cursor: pointer;
    }

    .ca-panel {
        display: flex;
        flex: 1;
        flex-direction: column;
        min-height: 0;
    }

    .ca-role {
        margin: 7px 10px 22px;
        color: #f0dfe7;
        font-size: 13px;
    }

    .ca-nav {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        scrollbar-width: thin;
    }

    .ca-nav .ca-link,
    .ca-nav .ca-pending,
    .ca-nav summary,
    .ca-logout button {
        display: flex;
        align-items: center;
        width: 100%;
        min-height: 44px;
        padding: 9px 12px;
        border-radius: 12px;
        color: inherit;
        font: inherit;
        font-size: 15px;
        line-height: 1.4;
        text-align: left;
    }

    .ca-nav .ca-link,
    .ca-nav summary,
    .ca-logout button {
        font-weight: 650;
        text-decoration: none;
        cursor: pointer;
    }

    .ca-nav details {
        margin: 4px 0;
    }

    .ca-nav summary {
        justify-content: space-between;
        list-style: none;
    }

    .ca-nav summary::-webkit-details-marker {
        display: none;
    }

    .ca-nav summary::after {
        content: "▸";
        color: #ffa8c5;
    }

    .ca-nav details[open] > summary::after {
        content: "▾";
    }

    .ca-submenu {
        display: grid;
        gap: 3px;
        padding: 3px 0 3px 9px;
    }

    .ca-nav .ca-pending {
        color: #b5bfca;
    }

    .ca-nav .ca-link:hover,
    .ca-nav summary:hover,
    .ca-toggle:hover,
    .ca-logout button:hover {
        background: rgba(255, 255, 255, .09);
    }

    .ca-nav .ca-link[aria-current="page"] {
        background: linear-gradient(105deg, #ff9ebe, #ff628f);
        color: #152232;
    }

    .ca-logout {
        margin: 16px 0 0;
    }

    .ca-logout button {
        border: 1px solid #65717c;
        background: transparent;
    }

    .campora-admin-sidebar :focus-visible {
        outline: 2px solid #ffb5ce;
        outline-offset: -2px;
    }

    @media (max-width: 760px) {
        .campora-admin-layout {
            display: block;
        }

        .campora-admin-sidebar {
            position: sticky;
            top: 0;
            z-index: 30;
            width: 100%;
            height: auto;
            padding: 8px 14px;
            background: #162636;
        }

        .ca-heading {
            min-height: 44px;
            padding: 0;
        }

        .ca-brand {
            font-size: 18px;
        }

        .ca-brand svg {
            width: 26px;
            height: 25px;
        }

        .campora-admin-sidebar[data-interaktif] .ca-toggle {
            display: inline-flex;
        }

        .campora-admin-sidebar[data-interaktif] .ca-panel {
            display: none;
            position: absolute;
            top: 100%;
            right: 0;
            left: 0;
            max-height: calc(100vh - 60px);
            max-height: calc(100dvh - 60px);
            padding: 0 14px 14px;
            overflow-y: auto;
            overscroll-behavior: contain;
            background: linear-gradient(155deg, #162636, #253244 78%, #422d46);
            box-shadow: 0 10px 18px rgba(21, 34, 50, .18);
        }

        .campora-admin-sidebar[data-interaktif][data-terbuka] .ca-panel {
            display: block;
        }

        .ca-nav {
            overflow: visible;
        }

        .ca-role {
            margin: 8px 10px;
        }

        .ca-logout {
            margin-top: 10px;
        }
    }
</style>

<aside class="campora-admin-sidebar" id="sidebar-admin" aria-label="Navigasi administrator">
    <div class="ca-heading">
        <a class="ca-brand" href="<?= $sidebarEscape($sidebarBase . '/admin/dashboard.php') ?>">
            <svg viewBox="0 0 36 32" aria-hidden="true">
                <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
                <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
            </svg>
            <span>CAMPORA</span>
        </a>

        <button class="ca-toggle" type="button"
                aria-expanded="false" aria-controls="panel-menu-admin">
            <span class="ca-toggle-icon" aria-hidden="true">☰</span>
            <span class="ca-toggle-label">Menu</span>
        </button>
    </div>

    <div class="ca-panel" id="panel-menu-admin">
        <p class="ca-role">Administrator</p>

        <nav class="ca-nav" aria-label="Menu admin">
            <a class="ca-link"
               href="<?= $sidebarEscape($sidebarBase . '/admin/dashboard.php') ?>"
               <?= $sidebarDashboardAktif ? 'aria-current="page"' : '' ?>>
                Dashboard admin
            </a>

            <?php foreach ($sidebarGrup as $namaGrup => $daftarMenu): ?>
                <?php $grupAktif = (bool) array_filter($daftarMenu, $sidebarAktif); ?>

                <details<?= $grupAktif ? ' open' : '' ?>>
                    <summary><?= $sidebarEscape($namaGrup) ?></summary>

                    <div class="ca-submenu">
                        <?php foreach ($daftarMenu as $label => $tujuan): ?>
                            <?php if (is_file($sidebarRoot . '/' . $tujuan)): ?>
                                <a class="ca-link"
                                   href="<?= $sidebarEscape($sidebarBase . '/' . $tujuan) ?>"
                                   <?= $sidebarAktif($tujuan) ? 'aria-current="page"' : '' ?>>
                                    <?= $sidebarEscape($label) ?>
                                </a>
                            <?php else: ?>
                                <span class="ca-pending" aria-disabled="true"
                                      title="Halaman ini belum tersedia">
                                    <?= $sidebarEscape($label) ?>
                                </span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>

            <a class="ca-link" href="<?= $sidebarEscape($sidebarBase . '/index.php') ?>">
                Beranda publik
            </a>
        </nav>

        <form class="ca-logout" action="<?= $sidebarEscape($sidebarBase . '/auth/logout.php') ?>"
              method="post">
            <input type="hidden" name="token" value="<?= $sidebarEscape($sidebarToken) ?>">
            <button type="submit">Keluar</button>
        </form>
    </div>
</aside>

<script>
(() => {
    const sidebar = document.getElementById('sidebar-admin');
    const tombol = sidebar.querySelector('.ca-toggle');
    const ikon = tombol.querySelector('.ca-toggle-icon');
    const label = tombol.querySelector('.ca-toggle-label');
    const layarPonsel = window.matchMedia('(max-width: 760px)');

    function aturMenu(terbuka) {
        sidebar.toggleAttribute('data-terbuka', terbuka);
        tombol.setAttribute('aria-expanded', String(terbuka));
        ikon.textContent = terbuka ? '✕' : '☰';
        label.textContent = terbuka ? 'Tutup' : 'Menu';
    }

    sidebar.setAttribute('data-interaktif', '');

    tombol.addEventListener('click', () => {
        aturMenu(!sidebar.hasAttribute('data-terbuka'));
    });

    document.addEventListener('click', (event) => {
        if (!sidebar.hasAttribute('data-terbuka')) return;

        const klikDiLuar = !sidebar.contains(event.target);
        const memilihHalaman = event.target.closest('a[href]');

        if (klikDiLuar || memilihHalaman) aturMenu(false);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && sidebar.hasAttribute('data-terbuka')) {
            aturMenu(false);
            tombol.focus();
        }
    });

    sidebar.addEventListener('focusout', (event) => {
        if (event.relatedTarget && !sidebar.contains(event.relatedTarget)) {
            aturMenu(false);
        }
    });

    layarPonsel.addEventListener('change', () => aturMenu(false));
    window.addEventListener('pageshow', () => aturMenu(false));
})();
</script>