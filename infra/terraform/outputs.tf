output "alb_dns_name" {
  description = "Public DNS name of the API Application Load Balancer."
  value       = aws_lb.api.dns_name
}

output "ecs_cluster_name" {
  description = "Name of the ECS Fargate cluster."
  value       = aws_ecs_cluster.main.name
}

output "rds_endpoint" {
  description = "Private endpoint of the RDS MySQL 8.4 instance."
  value       = aws_db_instance.main.address
}

output "redis_endpoint" {
  description = "Private primary endpoint of the ElastiCache Redis replication group."
  value       = aws_elasticache_replication_group.main.primary_endpoint_address
}

output "mq_amqp_endpoint" {
  description = "Private AMQPS endpoint of the Amazon MQ RabbitMQ broker."
  value       = aws_mq_broker.rabbitmq.instances[0].endpoints[0]
}
