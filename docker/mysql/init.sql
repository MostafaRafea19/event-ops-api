CREATE DATABASE IF NOT EXISTS event_ops_test;
GRANT ALL PRIVILEGES ON event_ops_test.* TO 'event_ops'@'%';

CREATE DATABASE IF NOT EXISTS notifications;
CREATE DATABASE IF NOT EXISTS notifications_test;
CREATE USER IF NOT EXISTS 'notifications'@'%' IDENTIFIED BY 'secret';
GRANT ALL PRIVILEGES ON notifications.* TO 'notifications'@'%';
GRANT ALL PRIVILEGES ON notifications_test.* TO 'notifications'@'%';

FLUSH PRIVILEGES;
