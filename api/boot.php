<?php
// Loads every lib and makes sure the database schema exists (cheap: CREATE ... IF NOT EXISTS).
foreach (glob(__DIR__ . '/lib/*.php') as $lib) require_once $lib;
date_default_timezone_set('Asia/Kolkata');
migrate(db()); seed(db());
