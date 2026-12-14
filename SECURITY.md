# Security Policy

## Supported Versions

Security updates are applied to the latest major release of **Laravel Webhook Shield**:

| Version | Supported          |
| ------- | ------------------ |
| 0.1.x     | :white_check_mark: |

## Reporting a Vulnerability

Because **Laravel Webhook Shield** handles cryptographic webhook signature verification, idempotency enforcement, and payload ingestion, we take security issues seriously.

**Please do not report security vulnerabilities through public GitHub issues, discussions, or pull requests.**

Instead, please report them privately using one of the following methods:

1. **Email:** Send details to **hello@rogramatic.com** with the subject line `[Security] Laravel Webhook Shield`.
2. **GitHub Private Vulnerability Reporting:** Submit a private advisory directly through the **Security** tab of this repository (if enabled).

### What to Include in Your Report

To help us reproduce and resolve the issue quickly, please include:

- A clear description of the vulnerability and its potential impact (e.g., signature bypass, timing attack, replay window bypass, dashboard authorization bypass).
- Step-by-step instructions or a proof-of-concept payload/request to reproduce the issue.
- Affected versions of **Laravel Webhook Shield**, **PHP**, and **Laravel**.
- Your buffer driver configuration (`redis` or `database`), if relevant.

### Disclosure Timeline

- **Acknowledgment:** You will receive an initial response within **48 hours** confirming receipt of your report.
- **Assessment & Fix:** Once confirmed, we will work on a patch and coordinate a release timeline with you before any public disclosure.
