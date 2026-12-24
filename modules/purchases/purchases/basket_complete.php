<?php
// Legacy duplicate of ../basket_complete.php. It debited the purchases/
// inventory account (1300) instead of expensing basket cost to 5000 at
// purchase, so baskets took two different accounting paths. One path only:
// redirect to the canonical page. Existing basket_cogs_repair entries stay
// reversible via edit/delete/status-cancel in the canonical code.
header('Location: ../basket_complete.php');
exit();
