# Android PC 定制镜像

本目录独立于仓库现有 PHP 项目，只用于 Android 13 x86_64 PC ISO 定制。

## 目标

- 为 x86_64 PC 制作可启动 ISO。
- 以 Bliss OS 16 为 Android 13 x86_64 基线。
- 内置面向应用的 Root 授权能力，并保留 APK 侧载安装。
- 使用 [WANGXINGHAO Logo](assets/brand-logo.webp)。

## 状态

Logo、基线和目标已记录，尚未生成 ISO。当前仓库不包含 Bliss OS 源码或可定制的基础 ISO，因而暂时不能构建或验证镜像。对 ARM-only APK，x86_64 系统还需要兼容层，无法承诺所有 APK 都能运行。

## 构建前需准备

1. Bliss OS 16 源码或可合法定制的基础 ISO。
2. 目标 PC 的启动需求：UEFI/Secure Boot、实体机或虚拟机。
3. 确认 Root 实现与 Bliss OS x86_64 的兼容性后再集成，避免生成无法启动的镜像。
