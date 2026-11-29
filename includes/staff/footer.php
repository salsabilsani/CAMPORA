<?php
declare(strict_types=1);
?>

<style>
    .campora-staff-layout {
        --staff-footer-height: 48px;
    }

    .campora-staff-layout > main::after {
        content: "";
        display: block;
        height: calc(
            var(--staff-footer-height)
            + env(safe-area-inset-bottom, 0px)
        );
    }

    .campora-staff-footer {
        position: fixed;
        right: 0;
        bottom: 0;
        left: var(--staff-sidebar-width, 240px);
        z-index: 10;
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: calc(
            var(--staff-footer-height)
            + env(safe-area-inset-bottom, 0px)
        );
        padding: 8px 16px calc(8px + env(safe-area-inset-bottom, 0px));
        border-top: 1px solid #dfcfc2;
        background: #fffaf5;
        color: #655852;
        font-family: inherit;
        font-size: 13px;
        line-height: 1.4;
        text-align: center;
    }

    .campora-staff-footer p {
        margin: 0;
    }

    @media (max-width: 760px) {
        .campora-staff-footer {
            left: 0;
        }
    }
</style>

<footer class="campora-staff-footer" aria-label="Footer staf">
    <p>&copy; <?= date('Y') ?> CAMPORA · Panel Staf</p>
</footer>