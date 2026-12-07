<script setup>
import ThemeToggle from './ThemeToggle.vue';
</script>

<template>
    <div class="auth">
        <div class="auth-hero">
            <div class="brand"><div class="brand-mark">B</div>BizDesk</div>
            <div>
                <slot name="hero" />
            </div>
            <div class="faint">
                <slot name="foot">Secure sign-in · locked after repeated wrong passwords</slot>
            </div>
        </div>
        <div class="auth-form">
            <ThemeToggle style="position: fixed; top: 16px; right: 16px" />
            <div class="box">
                <slot />
            </div>
        </div>
    </div>
</template>
