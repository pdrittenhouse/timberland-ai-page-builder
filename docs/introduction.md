---
slug: /
title: Introduction
sidebar_position: 1
---

# Timberland AI Page Builder

The Timberland AI Page Builder is a WordPress plugin that adds a sidebar to the block editor. It helps an editor turn a written description, a Figma frame or a design image into block content that uses the blocks and patterns registered on the site. When the existing blocks cannot express a design, it prepares a manual request for a developer.

It is designed to work with a site built on the Timberland framework: the framework arrives through the active theme, and the plugin reads that site's block manifest and catalogue.

## What it does

- Generates block layouts from a description, a Figma frame or an image, using a model provider you configure (Anthropic or OpenAI).
- Matches the request to the site's own patterns, asks clarifying questions, and shows a plan and structure before assembling content.
- Validates generated markup and reports gaps, meaning needs the available blocks could not express.
- Exports a **manual development request** (copy or download) that a person can give to a developer or an agent session.

## What it does not do

- It does not run a development agent or a worker service. A handoff is a record a person passes on.
- It does not apply changes to a real destination site automatically. Scoped configuration and content editing, promotion and verification are for disposable test projects. See the framework manual's status page (source path `docs/workflows/status.md` in the framework repository).

## Where to start

| You are | Read |
|---|---|
| Installing the plugin | [Installation](installation.md), then [Configuration](configuration.md) |
| An editor | [Everyday use](everyday-use.md) and [Manual development handoff](manual-development-handoff.md) |
| Working from a design | [Design intake](design-intake.md) |
| Changing existing content | [Scoped edits](CONFIGURATION-EDITING.md) |
| An administrator | [Privacy and costs](privacy-and-costs.md) and [Troubleshooting](troubleshooting.md) |
| An operator or tester | [Operator testing](OPERATOR-TESTING.md) |

## Shared framework documentation

Procedures shared with the framework live in its operator manual (`docs/operations/` in the framework repository): readiness stages, test environment setup, the check matrix, backup and recovery, controlled transition and human acceptance. This site links to them by source path. Where a hosted address is given it is only a convenience: the framework documentation is published from its main branch when the framework docs workflow runs, and that address may not be live.

## Building this documentation

This documentation is built locally from the plugin's `site/` folder. There is no publishing workflow for it. See the plugin `README.md`.
