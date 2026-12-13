<?php

require_once '../../includes/autoload.php';
require_once '../../includes/CSRF.php';
require_once '../../includes/session.php';
require_once '../../includes/config.php';
require_once '../../includes/defaults.php';
require_once '../../includes/authenticate.php';
require_once '../../includes/functions.php';

initAsyncJsonEndpoint();

echo json_encode(['ip' => get_public_ip_cached()]);
