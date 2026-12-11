<template>
  <!-- grid-cols-1 is not cosmetic: without it the single column below `sm` is an implicit auto track -->
  <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
    <slot />
  </div>
</template>
