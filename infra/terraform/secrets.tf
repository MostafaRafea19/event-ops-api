# Secret shells only; secret values are populated out-of-band and never committed to git.
# The RDS master user secret is intentionally NOT granted to ECS tasks; each service uses its own least-privilege DB user.

resource "aws_secretsmanager_secret" "api_app_key" {
  name        = "${local.name_prefix}/api/app-key"
  description = "Laravel APP_KEY for event-ops-api."
}

resource "aws_secretsmanager_secret" "payment_webhook_secret" {
  name        = "${local.name_prefix}/api/payment-webhook-secret"
  description = "HMAC signing secret for payment webhooks."
}

resource "aws_secretsmanager_secret" "api_db_credentials" {
  name        = "${local.name_prefix}/api/db-credentials"
  description = "Dedicated non-master MySQL credentials ({username, password}) for event-ops-api and workers."
}

resource "aws_secretsmanager_secret" "mq_credentials" {
  name        = "${local.name_prefix}/mq/credentials"
  description = "RabbitMQ credentials ({username, password}) for outbox-relay and notifications services."
}

resource "aws_secretsmanager_secret" "notifications_db_credentials" {
  name        = "${local.name_prefix}/notifications/db-credentials"
  description = "Dedicated non-master MySQL credentials ({username, password}) for services/notifications."
}

resource "aws_iam_role" "ecs_task_execution" {
  name = "${local.name_prefix}-ecs-task-execution"

  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect    = "Allow"
        Principal = { Service = "ecs-tasks.amazonaws.com" }
        Action    = "sts:AssumeRole"
      }
    ]
  })
}

resource "aws_iam_role_policy_attachment" "ecs_task_execution_base" {
  role       = aws_iam_role.ecs_task_execution.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
}

resource "aws_iam_role_policy" "ecs_read_secrets" {
  name = "${local.name_prefix}-ecs-read-secrets"
  role = aws_iam_role.ecs_task_execution.id

  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect = "Allow"
        Action = ["secretsmanager:GetSecretValue"]
        Resource = [
          aws_secretsmanager_secret.api_app_key.arn,
          aws_secretsmanager_secret.payment_webhook_secret.arn,
          aws_secretsmanager_secret.api_db_credentials.arn,
          aws_secretsmanager_secret.mq_credentials.arn,
          aws_secretsmanager_secret.notifications_db_credentials.arn,
        ]
      }
    ]
  })
}
