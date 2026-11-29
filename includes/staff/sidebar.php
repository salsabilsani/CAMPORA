<?php
declare(strict_types=1);

$stSidebarRoot = dirname(__DIR__, 2);
$stSidebarBase = '/campora';
$stSidebarHalaman = $_SERVER['SCRIPT_NAME'] ?? '';

$stSidebarEscape = static function ($nilai): string {
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

$stSidebarMenu = [
    [
        'nama' => 'Dashboard staf',
        'path' => 'staff/dashboard.php',
    ],
    [
        'nama' => 'Transaksi sewa',
        'path' => 'staff/penyewaan/transaksi/index.php',
    ],
    [
        'nama' => 'Pengambilan alat',
        'path' => 'staff/penyewaan/pengambilan/index.php',
    ],
    [
        'nama' => 'Pengembalian alat',
        'path' => 'staff/penyewaan/pengembalian/index.php',
    ],
    [
        'nama' => 'Pemeriksaan alat',
        'path' => 'staff/penyewaan/pemeriksaan/index.php',
    ],
    [
        'nama' => 'Pembatalan & refund',
        'path' => 'staff/penyewaan/pembatalan/index.php',
    ],
];

if (
    !isset($_SESSION['auth_token'])
    || !is_string($_SESSION['auth_token'])
    || $_SESSION['auth_token'] === ''
) {
    $_SESSION['auth_token'] = bin2hex(random_bytes(32));
}
?>

<style>
    .campora-staff-layout {
        --staff-sidebar-width: 240px;
        display: grid;
        grid-template-columns: var(--staff-sidebar-width) minmax(0, 1fr);
        min-height: 100vh;
        margin: 0;
    }

    .campora-staff-layout > main {
        min-width: 0;
    }

    .cs-sidebar,
    .cs-sidebar * {
        box-sizing: border-box;
    }

    .cs-sidebar {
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

    .cs-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 0 10px;
    }

    .cs-brand {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: inherit;
        text-decoration: none;
        font-size: 21px;
        font-weight: 800;
        letter-spacing: .04em;
    }

    .cs-brand svg {
        width: 30px;
        height: 28px;
    }

    .cs-toggle {
        display: none;
        align-items: center;
        justify-content: center;
        min-height: 42px;
        padding: 8px 13px;
        border: 1px solid #677381;
        border-radius: 12px;
        background: transparent;
        color: inherit;
        font: inherit;
        font-weight: 700;
        cursor: pointer;
    }

    .cs-panel {
        display: flex;
        flex: 1;
        flex-direction: column;
        min-height: 0;
    }

    .cs-role {
        margin: 8px 10px 26px;
        color: #f0dfe7;
        font-size: 13px;
    }

    .cs-nav {
        flex: 1;
        min-height: 0;
        overflow-y: auto;
        scrollbar-width: thin;
    }

    .cs-nav-label {
        margin: 22px 12px 10px;
        color: #c9b9c5;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: .08em;
        text-transform: uppercase;
    }

    .cs-link,
    .cs-pending {
        display: flex;
        align-items: center;
        min-height: 46px;
        margin-bottom: 5px;
        padding: 11px 12px;
        border-radius: 12px;
        color: inherit;
        font-size: 15px;
        line-height: 1.4;
        text-decoration: none;
    }

    .cs-link {
        font-weight: 650;
    }

    .cs-link:hover {
        background: rgb(255 255 255 / 9%);
    }

    .cs-link[aria-current="page"] {
        background: linear-gradient(105deg, #ff9ebe, #ff628f);
        color: #152232;
    }

    .cs-pending {
        color: #aab6c2;
        cursor: not-allowed;
    }

    .cs-public {
        margin-top: 22px;
    }

    .cs-logout {
        margin-top: 18px;
    }

    .cs-logout button {
        display: block;
        width: 100%;
        min-height: 44px;
        padding: 10px 12px;
        border: 1px solid #65717c;
        border-radius: 12px;
        background: transparent;
        color: inherit;
        font: inherit;
        font-weight: 700;
        text-align: left;
        cursor: pointer;
    }

    .cs-logout button:hover,
    .cs-toggle:hover {
        background: rgb(255 255 255 / 9%);
    }

    .cs-sidebar :focus-visible {
        outline: 2px solid #ffb5ce;
        outline-offset: 2px;
    }

    @media (max-width: 760px) {
        .campora-staff-layout {
            display: block;
        }

        .cs-sidebar {
            z-index: 30;
            width: 100%;
            height: auto;
            padding: 10px 14px;
            background: #162636;
        }

        .cs-heading {
            min-height: 44px;
            padding: 0;
        }

        .cs-brand {
            font-size: 18px;
        }

        .cs-sidebar[data-interaktif] .cs-toggle {
            display: inline-flex;
        }

        .cs-sidebar[data-interaktif] .cs-panel {
            display: none;
        }

        .cs-sidebar[data-terbuka] .cs-panel {
            display: flex;
            max-height: calc(100dvh - 90px);
            overflow-y: auto;
        }

        .cs-role {
            margin-top: 14px;
            margin-bottom: 16px;
        }

        .cs-nav {
            flex: none;
            overflow: visible;
        }

        .cs-logout {
            margin-bottom: 6px;
        }
    }
</style>

<aside class="cs-sidebar" id="sidebar-staf" aria-label="Navigasi staf">
    <div class="cs-heading">
        <a
            class="cs-brand"
            href="<?= $stSidebarEscape($stSidebarBase . '/staff/dashboard.php') ?>"
        >
            <svg viewBox="0 0 40 34" aria-hidden="true">
                <path d="M1 31 17 3 28 22 22 31 17 21 11 31Z" fill="#ff83ad"/>
                <path d="M20 14 26 5 39 31 29 31Z" fill="#ffc2d7"/>
            </svg>
            CAMPORA
        </a>

        <button
            class="cs-toggle"
            type="button"
            aria-controls="panel-menu-staf"
            aria-expanded="false"
        >Menu</button>
    </div>

    <div class="cs-panel" id="panel-menu-staf">
        <p class="cs-role">Staf operasional</p>

        <nav class="cs-nav" aria-label="Menu utama staf">
            <?php foreach ($stSidebarMenu as $urutan => $menu): ?>
                <?php
                $url = $stSidebarBase . '/' . $menu['path'];
                $tersedia = is_file($stSidebarRoot . '/' . $menu['path']);

                $aktif = $urutan === 0
                    ? $stSidebarHalaman === $url
                    : str_starts_with(
                        $stSidebarHalaman,
                        $stSidebarBase . '/' . dirname($menu['path']) . '/'
                    );
                ?>

                <?php if ($urutan === 1): ?>
                    <p class="cs-nav-label">Penyewaan</p>
                <?php endif; ?>

                <?php if ($tersedia): ?>
                    <a
                        class="cs-link"
                        href="<?= $stSidebarEscape($url) ?>"
                        <?= $aktif ? 'aria-current="page"' : '' ?>
                    >
                        <?= $stSidebarEscape($menu['nama']) ?>
                    </a>
                <?php else: ?>
                    <span class="cs-pending" aria-disabled="true">
                        <?= $stSidebarEscape($menu['nama']) ?>
                    </span>
                <?php endif; ?>
            <?php endforeach; ?>

            <a
                class="cs-link cs-public"
                href="<?= $stSidebarEscape($stSidebarBase . '/index.php') ?>"
            >Beranda publik</a>
        </nav>

        <form
            class="cs-logout"
            action="<?= $stSidebarEscape($stSidebarBase . '/auth/logout.php') ?>"
            method="post"
        >
            <input
                type="hidden"
                name="token"
                value="<?= $stSidebarEscape($_SESSION['auth_token']) ?>"
            >
            <button type="submit">Keluar</button>
        </form>
    </div>
</aside>

<script>
(() => {
    const sidebar = document.getElementById('sidebar-staf');
    const tombol = sidebar.querySelector('.cs-toggle');
    const layarKecil = window.matchMedia('(max-width: 760px)');

    sidebar.setAttribute('data-interaktif', '');

    function aturMenu(terbuka) {
        sidebar.toggleAttribute('data-terbuka', terbuka);
        tombol.setAttribute('aria-expanded', String(terbuka));
        tombol.textContent = terbuka ? 'Tutup' : 'Menu';
    }

    tombol.addEventListener('click', () => {
        aturMenu(!sidebar.hasAttribute('data-terbuka'));
    });

    document.addEventListener('click', (event) => {
        if (layarKecil.matches && !sidebar.contains(event.target)) {
            aturMenu(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (
            event.key === 'Escape'
            && sidebar.hasAttribute('data-terbuka')
        ) {
            aturMenu(false);
            tombol.focus();
        }
    });

    sidebar.addEventListener('click', (event) => {
        if (event.target.closest('a')) {
            aturMenu(false);
        }
    });

    layarKecil.addEventListener('change', () => aturMenu(false));
})();
</script>