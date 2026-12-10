<script setup>
// Areas × levels + money for a department or one person; with base, rows that differ from it are marked as changed.
const props = defineProps({
    areas: { type: Array, required: true },
    levels: { type: Array, required: true },
    modelValue: { type: Object, required: true },
    base: { type: Object, default: null },
    disabled: { type: Boolean, default: false },
    // The giver's own access: levels above it are locked, since nobody grants more than they hold.
    limit: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue']);

const LEVEL_LABELS = {
    none: 'None',
    view: 'View',
    edit: 'Edit',
    approve: 'Approve',
};

function setLevel(area, level) {
    const areas = { ...props.modelValue.areas, [area]: level };

    emit('update:modelValue', { ...props.modelValue, areas });
}

function setMoney(event) {
    emit('update:modelValue', { ...props.modelValue, money: event.target.checked });
}

function isAreaChanged(area) {
    return props.base !== null && props.base.areas[area] !== props.modelValue.areas[area];
}

function isAboveLimit(area, level) {
    return props.limit !== null && props.levels.indexOf(level) > props.levels.indexOf(props.limit.areas[area] ?? 'none');
}

function isMoneyChanged() {
    return props.base !== null && props.base.money !== props.modelValue.money;
}
</script>

<template>
    <div class="table-wrap">
        <table class="grid-acc">
            <tbody>
                <tr
                    v-for="area in areas"
                    :key="area.key"
                    :class="{ custom: isAreaChanged(area.key) }"
                >
                    <td>
                        <span class="t-main">{{ area.label }}</span>
                    </td>
                    <td class="num">
                        <div class="seg" role="radiogroup" :aria-label="area.label">
                            <button
                                v-for="level in levels"
                                :key="level"
                                type="button"
                                role="radio"
                                :aria-checked="modelValue.areas[area.key] === level"
                                :class="{ active: modelValue.areas[area.key] === level }"
                                :disabled="disabled || isAboveLimit(area.key, level)"
                                @click="setLevel(area.key, level)"
                            >
                                {{ LEVEL_LABELS[level] }}
                            </button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div :class="['money-row', 'row', 'between', 'mt', { custom: isMoneyChanged() }]">
        <div>
            <div class="t-main">Can see money (cost, profit, commission, vendor dues, expenses)</div>
            <div class="t-sub">Off = they work with quantities and selling prices only; the API never sends money fields.</div>
        </div>
        <input
            type="checkbox"
            class="switch"
            aria-label="Can see money"
            :checked="modelValue.money"
            :disabled="disabled || (limit !== null && !limit.money && !modelValue.money)"
            @change="setMoney"
        >
    </div>
</template>
