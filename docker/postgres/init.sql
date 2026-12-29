CREATE DATABASE event_ops_test OWNER event_ops;

CREATE ROLE notifications WITH LOGIN PASSWORD 'secret';
CREATE DATABASE notifications OWNER notifications;
CREATE DATABASE notifications_test OWNER notifications;
