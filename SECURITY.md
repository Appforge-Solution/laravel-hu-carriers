# Security policy

## Supported versions

The package has not reached 1.0 yet. Security fixes go into `main` and the latest `0.x` release.

| Version          | Supported |
| ---------------- | --------- |
| `main` / `0.x`   | ✓         |

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Report it privately through GitHub: open the repository's **Security** tab and choose **Report a vulnerability**. Include the affected version, how to reproduce it and the impact you see. You will get an answer within five working days, and we will agree on a disclosure date with you once a fix is ready.

## Handling credentials

This package sends carrier credentials (MyGLS password hash, MPL client secret, Foxpost API key, Packeta API password) only to the carriers' own HTTPS endpoints.

- Keep credentials in environment variables or a secrets manager, never in version control.
- `CarrierException::$responseBody` and `$context` hold the carrier's raw answer, which can include recipient names, addresses and phone numbers. Treat them as personal data when you log or report them.
- Labels and hand-over documents contain personal data too; store them with access control and delete them when you no longer need them.
