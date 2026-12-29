<?php
// ---- fill these in ----
const TELEGRAM_TOKEN = '9273080162:AAHQf0GFuRtlfN6tJoVNLKvjVJlw0nun8N8';
const TELEGRAM_CHAT_ID = '1817781578';
const COOKIE = 'session=.eJwtjstOwzAQRX8FeU0rz8N2nB0rthUS62g8ttWI0KIkRVSEf8ctbEY6V_dqzrcZ6lyWo-nX-VIezTBm0xsJiSSlqKqQCLKNVb0tjjA4sVAxklNSCZGSdKkSZS9WK2bsMnfFl5LUCyXODhwXAK4ddEIaKwYATAV8rNaxjU7AK1hrEWqAoDlyNU1kkmUdRNfxc1yvpocQQ2RL4PYMziG3ymUp858wOiIKh7ZLsurxllh0DVWmYbme9D_ZXp833p4OL7tGYWvH7wB2yA-We-QeeM8eIvJtusx1WM9v5dTGoOgZS_OtMQfHVaqST2QlMypH2wRA0v3lZZ7LaR3em7VpPJ-nafiYSx2_7qbm5xeu-mgr.aypkWw.KzUcvMI7NyLqKsuOran_N_tdb34';
const PAGES = [
    'Attendance' => 'https://pbscerp.siddharthaexam.in/student/attendance',
    'Results'    => 'https://pbscerp.siddharthaexam.in/student/results',
];

// ---- NEW: fill these in too, from your ERP login page's source (see previous message) ----
const LOGIN_URL = 'https://pbscerp.siddharthaexam.in/auth/login';
if (!defined('LOGIN_URL') || LOGIN_URL === '' || !defined('LOGIN_ROLL_FIELD') || LOGIN_ROLL_FIELD === '' || !defined('LOGIN_PASSWORD_FIELD') || LOGIN_PASSWORD_FIELD === '') {
    throw new Exception('ERP login config (LOGIN_URL, LOGIN_ROLL_FIELD, LOGIN_PASSWORD_FIELD) is missing from config.php.');
}
define('ADMIN_API_TOKEN', 'chandu@777');
// -----------------------
curl -X POST "https://api.telegram.org/bot<9273080162:AAHQf0GFuRtlfN6tJoVNLKvjVJlw0nun8N8>/setWebhook" \
  -d "url=https://<pbscerp-telegram-bot>.onrender.com/" \
  -d "secret_token=<chandu_777>"
