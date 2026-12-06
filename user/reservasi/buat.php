<?php
declare(strict_types=1);

// Semua pemesanan baru dilakukan melalui keranjang.
header('Location: ../../index.php#katalog', true, 303);
exit;