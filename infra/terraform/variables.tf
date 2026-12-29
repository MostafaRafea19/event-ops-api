variable "project_name" {
  description = "Short project identifier used as a resource prefix."
  type        = string
  default     = "event-ops"
}

variable "environment" {
  description = "Deployment environment name."
  type        = string
  default     = "staging"
}

variable "aws_region" {
  description = "AWS region for all resources."
  type        = string
  default     = "eu-central-1"
}

variable "vpc_cidr" {
  description = "CIDR block for the VPC."
  type        = string
  default     = "10.20.0.0/16"
}

variable "availability_zones" {
  description = "Two availability zones for public and private subnets."
  type        = list(string)
  default     = ["eu-central-1a", "eu-central-1b"]
}

variable "api_image" {
  description = "Container image URI for the API, queue, scheduler, and outbox-relay services."
  type        = string
}

variable "notifications_image" {
  description = "Container image URI for the standalone notifications consumer service."
  type        = string
}

variable "db_instance_class" {
  description = "RDS instance class for MySQL 8.4."
  type        = string
  default     = "db.t4g.medium"
}

variable "redis_node_type" {
  description = "ElastiCache node type for Redis."
  type        = string
  default     = "cache.t4g.micro"
}

variable "mq_instance_type" {
  description = "Amazon MQ broker instance type for RabbitMQ."
  type        = string
  default     = "mq.t3.micro"
}

variable "acm_certificate_arn" {
  description = "ARN of the ACM TLS certificate attached to the ALB HTTPS listener."
  type        = string
}

variable "mq_admin_password" {
  description = "Initial Amazon MQ admin password supplied out-of-band (never committed)."
  type        = string
  sensitive   = true
}
