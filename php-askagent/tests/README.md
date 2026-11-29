Test suite (not needed in production; delete this folder if you like). Needs PHP CLI, MariaDB/MySQL, curl:
start two `php -S` servers (app with ASK_CONFIG=tests/config.test.php, and tests/mock_services.php for fake OpenAI/WhatsApp), then `php tests/run.php`.
