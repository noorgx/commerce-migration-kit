variable "region" {
  type    = string
  default = "eu-central-1"
}

variable "domain_name" {
  type        = string
  description = "Store hostname, e.g. shop.example.com (ACM certificate is DNS-validated)"
}

variable "image" {
  type        = string
  description = "WooCommerce image built from woocommerce/Dockerfile, pushed by CI"
}

variable "instance_type" {
  type    = string
  default = "t4g.small"
}

variable "min_size" {
  type    = number
  default = 1
}

variable "max_size" {
  type    = number
  default = 3
}
