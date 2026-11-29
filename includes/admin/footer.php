<style>
    .campora-admin-layout {
        --tinggi-footer-admin: 48px;
    }

    /*
     * Sisakan ruang di akhir konten agar baris tabel terakhir
     * dan tombol Simpan bisa di-scroll sampai di atas footer.
     */
    .campora-admin-layout > main::after {
        content: "";
        display: block;
        height: calc(
            var(--tinggi-footer-admin) + env(safe-area-inset-bottom, 0px)
        );
    }

    .campora-admin-footer {
        position: fixed;
        bottom: 0;
        right: 0;
        left: var(--sidebar-lebar, 240px);
        z-index: 10;

        box-sizing: border-box;
        min-height: calc(
            var(--tinggi-footer-admin) + env(safe-area-inset-bottom, 0px)
        );
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 8px 16px calc(8px + env(safe-area-inset-bottom, 0px));

        background: #fffaf5;
        border-top: 1px solid #dfcfc2;
        color: #655852;
        font-family: inherit;
        font-size: 13px;
        line-height: 1.4;
        text-align: center;
    }

    .campora-admin-footer p {
        margin: 0;
    }

    @media (max-width: 760px) {
        .campora-admin-footer {
            left: 0;
        }
    }
</style>

<footer class="campora-admin-footer" aria-label="Footer admin">
    <p>&copy; <?= date('Y') ?> CAMPORA · Panel Admin</p>
</footer>