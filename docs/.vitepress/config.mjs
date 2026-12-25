import {defineConfig} from 'vitepress'

export default defineConfig({
    // Internal design notes, not part of the site
    srcExclude: ['superpowers/**'],

    title: 'Keep',
    description: "Keep your app's secrets in one place and deliver them with each deploy.",

    // Base URL for GitHub Pages (repository name)
    base: '/keep/',
    
    // Favicon - must include base path explicitly for head elements
    head: [
        ['link', { rel: 'icon', type: 'image/svg+xml', href: '/keep/logo.svg' }],
        ['link', { rel: 'alternate icon', type: 'image/svg+xml', href: '/keep/logo.svg' }],
        ['link', { rel: 'mask-icon', href: '/keep/logo.svg', color: '#000000' }]
    ],

    themeConfig: {
        // Logo in nav bar
        logo: '/logo.svg',
        // GitHub repository
        socialLinks: [
            {icon: 'github', link: 'https://github.com/stechstudio/keep'}
        ],

        // Navigation
        nav: [
            {text: 'Home', link: '/'},
            {text: 'Guide', link: '/guide/'}
        ],

        // Sidebar
        sidebar: [
            {text: 'Quick start', link: '/guide/'},
            {text: 'Access on AWS', link: '/guide/access'},
            {text: 'Encrypted files in git', link: '/guide/sops'},
            {text: 'Deploying', link: '/guide/deploying'},
            {text: 'Laravel Cloud', link: '/guide/laravel-cloud'},
            {text: 'Web UI and shell', link: '/guide/ui'},
            {text: 'The project file', link: '/guide/project-file'},
            {text: 'Commands', link: '/guide/commands'}
        ],

        // Footer
        footer: {
            message: 'Released under the MIT License.',
            copyright: 'Copyright © 2026 Signature Technology Studio, Inc'
        },

        // Edit link
        editLink: {
            pattern: 'https://github.com/stechstudio/keep/edit/main/docs/:path',
            text: 'Edit this page on GitHub'
        },

        // Search
        search: {
            provider: 'local'
        }
    }
})