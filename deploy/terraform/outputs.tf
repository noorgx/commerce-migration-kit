output "load_balancer_dns" {
  value = aws_lb.web.dns_name
}

output "certificate_validation" {
  description = "Create these DNS records to validate the certificate"
  value       = aws_acm_certificate.web.domain_validation_options
}
