# API Specific CI/CD Approach
This API complies with the `common-ci` approach.

The workflows pass `secrets: inherit`, and common-ci puts the secrets each job uses into the environment under their own names. The following secrets are required:
* `CI_ACCESS_TOKEN` - GitHub [access token](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens#about-personal-access-tokens) for cloning repos, creating PRs, etc.
    * Example: `github_pat_l0ng_r4nd0m_s7r1ng`
* `_51DEGREES_RESOURCE_KEY_BESPOKE` - [resource key](https://51degrees.com/documentation/_info__resource_keys.html?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=ci-readme.md&utm_term=api-specific-ci-cd-approach) for integration tests
    * Example: `R4nd0m-S7r1ng`
