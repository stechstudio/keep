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
    details: Each environment has its own encryption key. AWS or SOPS enforces access to it, not Keep.

  - title: Choose where they live
    details: Use AWS Parameter Store, AWS Secrets Manager, or encrypted files in git. The commands are the same.

  - title: Work the way you like
    details: Use the command line, an interactive shell, or a web page that runs only on your computer.

  - title: Deploy anywhere
    details: Write a .env file on your own servers, or send the values to Laravel Cloud.
---
