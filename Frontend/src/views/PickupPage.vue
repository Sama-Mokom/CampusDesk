<script setup lang="ts">
import PageHeader from '@/components/ui/PageHeader.vue'
import PickupVerifyPanel from '@/components/pickup/PickupVerifyPanel.vue'
import PickupAwaitingTable from '@/components/pickup/PickupAwaitingTable.vue'
</script>

<template>
  <div class="space-y-6">
    <PageHeader
      eyebrow="Collection desk"
      title="Verify receipts and release documents"
      description="Students must present their pickup receipt. The recorded handover is what closes the request."
    />

    <PickupVerifyPanel />
    <PickupAwaitingTable />
  </div>
</template>
