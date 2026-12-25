---
layout: home

hero:
  name: "Keep"
  text: "Secrets that ship with your deploy"
  tagline: Keep your app's secrets in one place and deliver them to every server with the next deploy.
  actions:
    - theme: brand
      text: Quick start
      link: /guide/
    - theme: alt
      text: View on GitHub
      link: https://github.com/stechstudio/keep

features:
  - title: Set it once
    details: Share values between environments. Every server that needs a new secret has it after the next deploy.

  - title: Never deploy without one
    details: If a secret is missing, the deploy stops, names it, and leaves the old .env file alone.

  - title: Decide who opens what
    details: Each environment has its own encryption key. AWS enforces access to it, not Keep.
---
