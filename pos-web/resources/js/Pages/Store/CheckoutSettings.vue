<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import Button from '@/Components/ui/Button.vue'
import Card from '@/Components/ui/Card.vue'

type Voucher = { id: string; code: string; name: string; discount_type: 'amount'|'percentage'; discount_value: number; min_subtotal: number; max_discount: number|null; starts_at: number|null; ends_at: number|null; active: boolean }
const props = defineProps<{ store: {id:number;name:string}; checkout_settings: any; vouchers: Voucher[] }>()
const settings = useForm({ checkout_settings: { ...props.checkout_settings, payment_methods: { ...props.checkout_settings.payment_methods } } })
const emptyVoucher = () => ({ code:'', name:'', discount_type:'amount' as 'amount'|'percentage', discount_value:1, min_subtotal:0, max_discount:null as number|null, starts_at:null as number|null, ends_at:null as number|null, active:true })
const voucher = useForm({ ...emptyVoucher(), id: null as string|null })
function toLocal(value:number|null) { if(!value)return ''; const d=new Date(value); return new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,16) }
function fromLocal(value:string) { return value ? new Date(value).getTime() : null }
function saveVoucher() { const id=voucher.id; if(id) voucher.put(route('store.vouchers.update',id), { preserveScroll:true, onSuccess:()=>voucher.reset() }); else voucher.post(route('store.vouchers.store'), { preserveScroll:true, onSuccess:()=>voucher.reset() }) }
function editVoucher(row: Voucher) { voucher.id=row.id; voucher.code=row.code; voucher.name=row.name; voucher.discount_type=row.discount_type; voucher.discount_value=row.discount_value; voucher.min_subtotal=row.min_subtotal; voucher.max_discount=row.max_discount; voucher.starts_at=row.starts_at; voucher.ends_at=row.ends_at; voucher.active=row.active }
function deleteVoucher(row: Voucher) { if (confirm(`Arsipkan voucher ${row.code}?`)) voucher.delete(route('store.vouchers.delete', row.id), { preserveScroll:true }) }
</script>

<template>
  <AppLayout title="Pengaturan POS" :subtitle="`Pajak, pembulatan, metode pembayaran, dan voucher · ${store.name}`">
    <div class="grid gap-4 xl:grid-cols-2">
      <Card title="Pajak, pembulatan & pembayaran">
        <form class="space-y-4" @submit.prevent="settings.put(route('store.checkout-settings.update'))">
          <label class="flex items-center gap-3 text-sm"><input v-model="settings.checkout_settings.tax_enabled" type="checkbox"> Aktifkan pajak otomatis</label>
          <div class="grid grid-cols-2 gap-3">
            <label class="space-y-1 text-xs">Jenis pajak<select v-model="settings.checkout_settings.tax_type" class="h-10 w-full rounded-xl border px-3"><option value="ppn">PPN</option><option value="pb1">PB1</option></select></label>
            <label class="space-y-1 text-xs">Tarif (%)<input :value="settings.checkout_settings.tax_rate_bps/100" type="number" min="0" max="100" step="0.01" class="h-10 w-full rounded-xl border px-3" @input="settings.checkout_settings.tax_rate_bps=Math.round(Number(($event.target as HTMLInputElement).value)*100)"></label>
          </div>
          <label class="flex items-center gap-3 text-sm"><input v-model="settings.checkout_settings.rounding_enabled" type="checkbox"> Aktifkan pembulatan total</label>
          <div class="grid grid-cols-2 gap-3"><label class="space-y-1 text-xs">Kelipatan<select v-model.number="settings.checkout_settings.rounding_unit" class="h-10 w-full rounded-xl border px-3"><option :value="10">Puluhan</option><option :value="100">Ratusan</option></select></label><label class="space-y-1 text-xs">Arah<select v-model="settings.checkout_settings.rounding_mode" class="h-10 w-full rounded-xl border px-3"><option value="up">Ke atas</option><option value="down">Ke bawah</option></select></label></div>
          <fieldset class="space-y-2"><legend class="text-sm font-semibold">Metode pembayaran yang tersedia</legend><label v-for="(label,key) in {cash:'Tunai',qris:'QRIS',transfer:'Transfer',edc:'EDC'}" :key="key" class="mr-4 inline-flex items-center gap-2 text-sm"><input v-model="settings.checkout_settings.payment_methods[key]" type="checkbox">{{ label }}</label></fieldset>
          <p v-if="settings.errors.checkout_settings" role="alert" class="text-sm text-danger">{{ settings.errors.checkout_settings }}</p>
          <Button type="submit" :disabled="settings.processing">Simpan pengaturan POS</Button>
        </form>
      </Card>
      <Card title="Voucher diskon" description="Diskon voucher dihitung sebelum PPN/PB1. Persentase memakai subtotal setelah diskon manual.">
        <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="saveVoucher">
          <label class="space-y-1 text-xs">Kode<input v-model="voucher.code" required maxlength="64" class="h-10 w-full rounded-xl border px-3"></label><label class="space-y-1 text-xs">Nama<input v-model="voucher.name" required maxlength="120" class="h-10 w-full rounded-xl border px-3"></label>
          <label class="space-y-1 text-xs">Jenis<select v-model="voucher.discount_type" class="h-10 w-full rounded-xl border px-3"><option value="amount">Nominal (Rp)</option><option value="percentage">Persentase (%)</option></select></label><label class="space-y-1 text-xs">Nilai<input v-model.number="voucher.discount_value" required type="number" min="1" :max="voucher.discount_type==='percentage'?100:undefined" class="h-10 w-full rounded-xl border px-3"></label>
          <label class="space-y-1 text-xs">Minimum subtotal<input v-model.number="voucher.min_subtotal" type="number" min="0" class="h-10 w-full rounded-xl border px-3"></label><label class="space-y-1 text-xs">Maksimum diskon (opsional)<input v-model.number="voucher.max_discount" type="number" min="1" class="h-10 w-full rounded-xl border px-3"></label>
          <label class="space-y-1 text-xs">Mulai<input :value="toLocal(voucher.starts_at)" type="datetime-local" class="h-10 w-full rounded-xl border px-3" @input="voucher.starts_at=fromLocal(($event.target as HTMLInputElement).value)"></label><label class="space-y-1 text-xs">Berakhir<input :value="toLocal(voucher.ends_at)" type="datetime-local" class="h-10 w-full rounded-xl border px-3" @input="voucher.ends_at=fromLocal(($event.target as HTMLInputElement).value)"></label>
          <label class="flex items-center gap-2 text-sm"><input v-model="voucher.active" type="checkbox">Aktif</label><Button type="submit" :disabled="voucher.processing">{{ voucher.id?'Simpan perubahan':'Tambah voucher' }}</Button>
        </form>
        <p v-if="voucher.errors.code || voucher.errors.discount_value" role="alert" class="mt-2 text-sm text-danger">{{ voucher.errors.code || voucher.errors.discount_value }}</p>
        <ul class="mt-4 divide-y divide-border"> <li v-for="row in vouchers" :key="row.id" class="flex items-center justify-between gap-3 py-3 text-sm"><div><b>{{ row.code }}</b> · {{ row.name }}<p class="text-xs text-ink-muted">{{ row.discount_type==='amount'?'Rp '+row.discount_value:row.discount_value+'%' }} · {{ row.active?'Aktif':'Nonaktif' }}</p></div><div class="flex gap-2"><Button variant="outline" size="sm" @click="editVoucher(row)">Ubah</Button><Button variant="ghost" size="sm" @click="deleteVoucher(row)">Arsipkan</Button></div></li></ul>
      </Card>
    </div>
  </AppLayout>
</template>
