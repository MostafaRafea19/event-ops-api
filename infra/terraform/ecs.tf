resource "aws_ecs_cluster" "main" {
  name = "${local.name_prefix}-cluster"
}

resource "aws_cloudwatch_log_group" "ecs" {
  name              = "/ecs/${local.name_prefix}"
  retention_in_days = 14
}

resource "aws_lb" "api" {
  name               = "${local.name_prefix}-alb"
  internal           = false
  load_balancer_type = "application"
  security_groups    = [aws_security_group.alb.id]
  subnets            = aws_subnet.public[*].id
}

resource "aws_lb_target_group" "api" {
  name        = "${local.name_prefix}-api-tg"
  port        = 8080
  protocol    = "HTTP"
  target_type = "ip"
  vpc_id      = aws_vpc.main.id

  health_check {
    path                = "/up"
    port                = "8080"
    healthy_threshold   = 2
    unhealthy_threshold = 3
  }
}

resource "aws_lb_listener" "api_http_redirect" {
  load_balancer_arn = aws_lb.api.arn
  port              = 80
  protocol          = "HTTP"

  default_action {
    type = "redirect"

    redirect {
      port        = "443"
      protocol    = "HTTPS"
      status_code = "HTTP_301"
    }
  }
}

resource "aws_lb_listener" "api_https" {
  load_balancer_arn = aws_lb.api.arn
  port              = 443
  protocol          = "HTTPS"
  ssl_policy        = "ELBSecurityPolicy-TLS13-1-2-2021-06"
  certificate_arn   = var.acm_certificate_arn

  default_action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.api.arn
  }
}

locals {
  # Extract hostname only from Amazon MQ endpoint URL (e.g. amqps://b-xxx.mq.region.amazonaws.com:5671).
  mq_host = split(":", replace(aws_mq_broker.rabbitmq.instances[0].endpoints[0], "amqps://", ""))[0]

  api_common_env = [
    { name = "APP_ENV", value = var.environment },
    { name = "DB_CONNECTION", value = "mysql" },
    { name = "DB_HOST", value = aws_db_instance.main.address },
    { name = "DB_PORT", value = "3306" },
    { name = "DB_DATABASE", value = aws_db_instance.main.db_name },
    { name = "REDIS_SCHEME", value = "tls" },
    { name = "REDIS_HOST", value = aws_elasticache_replication_group.main.primary_endpoint_address },
    { name = "REDIS_PORT", value = "6379" },
    { name = "RABBITMQ_HOST", value = local.mq_host },
    { name = "RABBITMQ_PORT", value = "5671" },
    { name = "RABBITMQ_TLS", value = "true" },
  ]

  api_common_secrets = [
    { name = "APP_KEY", valueFrom = aws_secretsmanager_secret.api_app_key.arn },
    { name = "PAYMENT_WEBHOOK_SECRET", valueFrom = aws_secretsmanager_secret.payment_webhook_secret.arn },
    { name = "DB_USERNAME", valueFrom = "${aws_secretsmanager_secret.api_db_credentials.arn}:username::" },
    { name = "DB_PASSWORD", valueFrom = "${aws_secretsmanager_secret.api_db_credentials.arn}:password::" },
    { name = "RABBITMQ_USER", valueFrom = "${aws_secretsmanager_secret.mq_credentials.arn}:username::" },
    { name = "RABBITMQ_PASSWORD", valueFrom = "${aws_secretsmanager_secret.mq_credentials.arn}:password::" },
  ]

  fargate_services = {
    api = {
      image          = var.api_image
      command        = null
      cpu            = 512
      memory         = 1024
      desired_count  = 2
      security_group = aws_security_group.api.id
      environment    = local.api_common_env
      secrets        = local.api_common_secrets
      attach_alb     = true
    }
    queue = {
      image          = var.api_image
      command        = ["php", "artisan", "queue:work", "redis", "--sleep=1", "--tries=3", "--backoff=5"]
      cpu            = 256
      memory         = 512
      desired_count  = 1
      security_group = aws_security_group.workers.id
      environment    = local.api_common_env
      secrets        = local.api_common_secrets
      attach_alb     = false
    }
    scheduler = {
      image          = var.api_image
      command        = ["php", "artisan", "schedule:work"]
      cpu            = 256
      memory         = 512
      desired_count  = 1
      security_group = aws_security_group.workers.id
      environment    = local.api_common_env
      secrets        = local.api_common_secrets
      attach_alb     = false
    }
    outbox-relay = {
      image          = var.api_image
      command        = ["php", "artisan", "outbox:relay", "--sleep=1", "--batch=50", "--lease=30"]
      cpu            = 256
      memory         = 512
      desired_count  = 1
      security_group = aws_security_group.workers.id
      environment    = local.api_common_env
      secrets        = local.api_common_secrets
      attach_alb     = false
    }
    notifications = {
      image          = var.notifications_image
      command        = ["php", "artisan", "notifications:consume"]
      cpu            = 256
      memory         = 512
      desired_count  = 1
      security_group = aws_security_group.notifications.id
      environment = [
        { name = "APP_ENV", value = var.environment },
        { name = "DB_CONNECTION", value = "mysql" },
        { name = "DB_HOST", value = aws_db_instance.main.address },
        { name = "DB_PORT", value = "3306" },
        { name = "DB_DATABASE", value = "notifications" },
        { name = "RABBITMQ_HOST", value = local.mq_host },
        { name = "RABBITMQ_PORT", value = "5671" },
        { name = "RABBITMQ_TLS", value = "true" },
      ]
      secrets = [
        { name = "DB_USERNAME", valueFrom = "${aws_secretsmanager_secret.notifications_db_credentials.arn}:username::" },
        { name = "DB_PASSWORD", valueFrom = "${aws_secretsmanager_secret.notifications_db_credentials.arn}:password::" },
        { name = "RABBITMQ_USER", valueFrom = "${aws_secretsmanager_secret.mq_credentials.arn}:username::" },
        { name = "RABBITMQ_PASSWORD", valueFrom = "${aws_secretsmanager_secret.mq_credentials.arn}:password::" },
      ]
      attach_alb = false
    }
  }
}

resource "aws_ecs_task_definition" "service" {
  for_each = local.fargate_services

  family                   = "${local.name_prefix}-${each.key}"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = tostring(each.value.cpu)
  memory                   = tostring(each.value.memory)
  execution_role_arn       = aws_iam_role.ecs_task_execution.arn

  container_definitions = jsonencode([
    merge(
      {
        name        = each.key
        image       = each.value.image
        essential   = true
        environment = each.value.environment
        secrets     = each.value.secrets
        logConfiguration = {
          logDriver = "awslogs"
          options = {
            awslogs-group         = aws_cloudwatch_log_group.ecs.name
            awslogs-region        = var.aws_region
            awslogs-stream-prefix = each.key
          }
        }
      },
      each.value.command != null ? { command = each.value.command } : {},
      each.value.attach_alb ? { portMappings = [{ containerPort = 8080, protocol = "tcp" }] } : {},
    )
  ])
}

resource "aws_ecs_service" "service" {
  for_each = local.fargate_services

  name            = "${local.name_prefix}-${each.key}"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.service[each.key].arn
  desired_count   = each.value.desired_count
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.private[*].id
    security_groups  = [each.value.security_group]
    assign_public_ip = false
  }

  dynamic "load_balancer" {
    for_each = each.value.attach_alb ? [1] : []
    content {
      target_group_arn = aws_lb_target_group.api.arn
      container_name   = "api"
      container_port   = 8080
    }
  }
}
