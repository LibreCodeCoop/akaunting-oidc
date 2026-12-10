# Contributions

Independent Akaunting authentication module; not a core fork. Keep the OIDC
protocol in reviewed libraries. Never trust e-mail for account association.
Do not edit the Akaunting core, its user tables, or financial data in tests.
Test only disposable databases and test identity providers. No production
secrets, tokens, personal identifiers, or customer data in source, logs or CI.
Keep native company and role authorization; changes to credentials, mappings
and sessions require negative tests. Use Conventional Commits, GPG and DCO.
