# Security Policy

## Supported Versions

Security updates and patches are provided for the following release lines of the `php-arazzo/*` monorepo packages:

| Version | Supported |
| ------- | --------- |
| `1.0.x` | Yes       |
| `< 1.0` | No        |

> **Note:** During the `1.0.x` pre-release (`alpha`) cycle, security fixes are applied directly to `main` and included in the next pre-release tag.

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues, discussions, or pull requests.**

Report vulnerabilities privately through one of the following channels:

1. **GitHub Security Advisories (preferred):**
   [https://github.com/PHP-Arazzo/php-arazzo/security/advisories/new](https://github.com/PHP-Arazzo/php-arazzo/security/advisories/new)
2. **Maintainer Email:**
   `mohammedalsayed9688@gmail.com`

### What to Include

To help us reproduce and triage the issue quickly, please include:

- Affected package(s) (for example, `php-arazzo/arazzo-document`, `php-arazzo/arazzo-sources`, `php-arazzo/arazzo-protocol-http`) and version or commit SHA
- A minimal reproduction case (such as an Arazzo, OpenAPI, WSDL, or `.proto` fixture and PHP snippet)
- Description of the potential security impact and any suggested remediation

## Response SLA Targets

We aim to follow these response timelines for all valid private vulnerability reports:

- **Initial acknowledgement:** within **48 hours**
- **Triage & severity assessment:** within **5 business days**
- **Fix & coordinated disclosure:** within **14 days** for critical and high-severity vulnerabilities (or an agreed embargo window for complex changes)

Once a fix is verified, we will coordinate release timing and credit reporters in the published security advisory unless anonymity is requested.

## Security Scope & Hardening

`php-arazzo` parses untrusted API workflow specifications and dispatches network requests across multiple protocols. Security reports are especially welcome for bypasses or regressions in the following hardened areas:

- **YAML Parsing & DoS Hardening (`php-arazzo/arazzo-document`):** Input byte limits, nesting depth bounds, and YAML anchor/alias expansion checks (`YamlPolicy`, `DecodePolicy`, `YamlSecurityScanner`) designed to prevent YAML bomb ("billion laughs") attacks.
- **SSRF & Outbound Transport Safety (`php-arazzo/arazzo-sources`, `php-arazzo/arazzo-protocol-http`, `php-arazzo/arazzo-protocol-mqtt`, `php-arazzo/arazzo-protocol-soap`, `php-arazzo/arazzo-protocol-rpc`):** Scheme restrictions, private/loopback/link-local IP blocking, IPv6 zone-ID stripping, octal/ambiguous IPv4 rejection, redirect ceilings, and outbound safety guards (`NetworkPolicy`, `OutboundSafetyPolicy`, `FetchPolicy`, MQTT `MqttPolicy`/guard with pre-connect IP pinning).
- **XML & XXE Hardening (`php-arazzo/arazzo-expression`, `php-arazzo/arazzo-protocol-soap`, `php-arazzo/arazzo-sources`):** Prevention of XML External Entity (XXE) expansion and network fetches (`LIBXML_NONET`) during SOAP envelope, WSDL/XSD, and XPath evaluation, alongside bounded DOM/XPath resource budgets (`XpathBudget`).
- **ReDoS & Execution Budgets (`php-arazzo/arazzo-contracts`, `php-arazzo/arazzo-expression`, `php-arazzo/arazzo-runner`):** PCRE backtracking and recursion caps via `RegexBudgetGuard` (forcing `(*NO_JIT)` so `pcre.recursion_limit` is respected), `JsonPathBudget`, `XpathBudget`, and workflow step/cycle/depth limits (`ExecutionBudgets`, `ExecutionPolicy`).

### Out of Scope

- Workflows intentionally configured by operators with permissive `NetworkPolicy` or `FetchPolicy` overrides targeting internal hosts
- Vulnerabilities exclusively inside third-party dependencies or PHP extensions without a `php-arazzo` bypass or misconfiguration (please report those upstream, though we welcome a notice if a minimum version constraint bump is needed)
