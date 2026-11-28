<script setup lang="ts">
import { computed } from 'vue'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/ui/PageHeader.vue'
import PickupVerifyPanel from '@/components/pickup/PickupVerifyPanel.vue'
import PickupAwaitingTable from '@/components/pickup/PickupAwaitingTable.vue'

const { user } = useAuth()

const canOverride = computed(
  () => user.value?.staff_profile?.admin_level === 'dept_admin'
)
</script>

<template>
  <div class="space-y-6">
    <PageHeader
      eyebrow="Collection desk"
      title="Verify receipts and release documents"
      description="Students must present their pickup receipt. The recorded handover is what closes the request."
    />

    <PickupVerifyPanel />
    <PickupAwaitingTable :can-override="canOverride" />
  </div>
</template>
