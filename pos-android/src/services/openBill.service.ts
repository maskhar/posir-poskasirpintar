import type { Db, Sale } from '@/db/types'
import { persist } from '@/db/sqlite'
import { nowMs } from '@/lib/datetime'
import { SaleItemRepository } from '@/repositories/saleItem.repo'
import { SaleRepository } from '@/repositories/sale.repo'
import { CashierSessionRepository } from '@/repositories/cashierSession.repo'
import {
  assertDeviceId,
  assertPayment,
  assertCashierSession,
  CheckoutError,
  saleAmounts,
  type CheckoutResult,
  type CompleteOpenBillInput,
  type HoldOpenBillInput,
  type OpenBillAccessInput,
  type OpenBillLabelInput,
  type ReholdOpenBillInput,
} from '@/services/checkout.contract'
import { prepareCloudCheckout } from '@/services/checkoutPolicy'
import { createPaymentEvidence } from '@/services/paymentEvidence.service'
import { materializeManualLines } from '@/services/manualCartItems'
import { assertValidModifiersForSale } from '@/services/modifierSelection'
import {
  applySaleStock,
  createSaleCashflow,
  validateSaleStock,
} from '@/services/saleCompletion.service'

function openBillLabel(sale: Sale, input: OpenBillLabelInput): string | null {
  if (input.label !== undefined) return input.label
  if (input.note !== undefined) return input.note
  return sale.open_bill_label
}

export function resolvedOpenBillCustomerName(customerName: string | null | undefined, existing: string | null): string | null {
  return customerName === undefined ? existing : customerName?.trim() || null
}

function assertOrigin(sale: Sale, deviceId: string): void {
  if (sale.origin_device_id !== deviceId) {
    throw new CheckoutError({ kind: 'foreign-device', saleId: sale.id })
  }
}

async function findOpenBill(repository: SaleRepository, saleId: string): Promise<Sale> {
  const sale = await repository.findById(saleId)
  if (sale === null) throw new CheckoutError({ kind: 'sale-not-found', saleId })
  if (sale.status !== 'open') throw new CheckoutError({ kind: 'sale-not-open', saleId })
  return sale
}

export class OpenBillService {
  constructor(
    private readonly db: Db,
    private readonly syncProductStock = true,
    private readonly ensureAuthoritativePull?: () => Promise<boolean>,
  ) {}

  async hold(input: HoldOpenBillInput): Promise<CheckoutResult> {
    await assertValidModifiersForSale(this.db, input.lines)
    const amounts = saleAmounts(input.lines, input.discount, input.checkoutPricing)
    assertDeviceId(input.deviceId)
    if (input.devicePrefix.trim().length === 0) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Prefix perangkat wajib diisi' })
    }
    const openedAt = nowMs()
    const result = await this.db.transaction(async (tx) => {
      const sales = new SaleRepository(tx)
      const sale = await sales.create({
        session_id: null,
        number: await sales.nextNumber(input.devicePrefix, openedAt),
        subtotal: amounts.subtotal,
        discount: amounts.discount,
        discount_mode: amounts.discountMode ?? 'amount',
        discount_value: amounts.discountValue ?? input.discount ?? 0,
        voucher_code: amounts.voucherCode ?? null,
        voucher_discount: amounts.voucherDiscount ?? 0,
        tax: amounts.tax ?? 0,
        tax_type: amounts.taxType ?? null,
        tax_rate_bps: amounts.taxRateBps ?? 0,
        rounding_amount: amounts.roundingAmount ?? 0,
        total: amounts.total,
        paid: 0,
        change_due: 0,
        payment_method: 'cash',
        payment_allocations: null,
        status: 'open',
        open_bill_label: input.label ?? input.note ?? null,
        customer_name: resolvedOpenBillCustomerName(input.customerName, null),
        void_reason: null,
        voided_at: null,
        void_approval_method: null,
        voided_by_name_snapshot: null,
        void_approver_name_snapshot: null,
        cash_returned_amount: 0,
        opened_at: openedAt,
        origin_device_id: input.deviceId,
        sold_at: null,
      })
      const items = await new SaleItemRepository(tx).createSnapshots(sale.id, input.lines)
      return { sale, items }
    })
    await persist()
    return result
  }

  async view(saleId: string): Promise<CheckoutResult> {
    const sale = await findOpenBill(new SaleRepository(this.db), saleId)
    const items = await new SaleItemRepository(this.db).bySale(sale.id)
    return { sale, items }
  }

  async resume(input: OpenBillAccessInput): Promise<CheckoutResult> {
    assertDeviceId(input.deviceId)
    const result = await this.view(input.saleId)
    assertOrigin(result.sale, input.deviceId)
    return result
  }

  async rehold(input: ReholdOpenBillInput): Promise<CheckoutResult> {
    await assertValidModifiersForSale(this.db, input.lines)
    const amounts = saleAmounts(input.lines, input.discount, input.checkoutPricing)
    assertDeviceId(input.deviceId)
    const result = await this.db.transaction(async (tx) => {
      const sales = new SaleRepository(tx)
      const sale = await findOpenBill(sales, input.saleId)
      assertOrigin(sale, input.deviceId)
      const updated = await sales.update(sale.id, {
        subtotal: amounts.subtotal,
        discount: amounts.discount,
        discount_mode: amounts.discountMode ?? 'amount',
        discount_value: amounts.discountValue ?? input.discount ?? 0,
        voucher_code: amounts.voucherCode ?? null,
        voucher_discount: amounts.voucherDiscount ?? 0,
        tax: amounts.tax ?? 0,
        tax_type: amounts.taxType ?? null,
        tax_rate_bps: amounts.taxRateBps ?? 0,
        rounding_amount: amounts.roundingAmount ?? 0,
        total: amounts.total,
        open_bill_label: openBillLabel(sale, input),
        customer_name: resolvedOpenBillCustomerName(input.customerName, sale.customer_name),
      })
      if (updated === null) throw new CheckoutError({ kind: 'sale-not-found', saleId: sale.id })
      const items = await new SaleItemRepository(tx).replaceActiveSnapshots(sale.id, input.lines)
      return { sale: updated, items }
    })
    await persist()
    return result
  }

  async discard(input: OpenBillAccessInput): Promise<void> {
    assertDeviceId(input.deviceId)
    await this.db.transaction(async (tx) => {
      const sales = new SaleRepository(tx)
      const sale = await findOpenBill(sales, input.saleId)
      assertOrigin(sale, input.deviceId)
      await sales.softDelete(sale.id)
      await new SaleItemRepository(tx).tombstoneActiveBySale(sale.id)
    })
    await persist()
  }

  async complete(input: CompleteOpenBillInput): Promise<CheckoutResult> {
    await assertValidModifiersForSale(this.db, input.lines)
    const amounts = saleAmounts(input.lines, input.discount, input.checkoutPricing)
    assertPayment(input, amounts.total)
    assertCashierSession(input)
    assertDeviceId(input.deviceId)
    const offlineProtected = !this.syncProductStock
      ? await prepareCloudCheckout(this.db, this.ensureAuthoritativePull)
      : false
    const occurredAt = nowMs()
    const result = await this.db.transaction(async (tx) => {
      const activeSession = await new CashierSessionRepository(tx).current()
      if (activeSession?.id !== input.sessionId) throw new CheckoutError({ kind: 'session-required' })
      const sales = new SaleRepository(tx)
      const sale = await findOpenBill(sales, input.saleId)
      assertOrigin(sale, input.deviceId)
      const lines = await materializeManualLines(tx, input.lines)
      const stock = await validateSaleStock(tx, lines, offlineProtected)
      const updated = await sales.update(sale.id, {
        session_id: input.sessionId ?? null,
        subtotal: amounts.subtotal,
        discount: amounts.discount,
        discount_mode: amounts.discountMode ?? 'amount',
        discount_value: amounts.discountValue ?? input.discount ?? 0,
        voucher_code: amounts.voucherCode ?? null,
        voucher_discount: amounts.voucherDiscount ?? 0,
        tax: amounts.tax ?? 0,
        tax_type: amounts.taxType ?? null,
        tax_rate_bps: amounts.taxRateBps ?? 0,
        rounding_amount: amounts.roundingAmount ?? 0,
        total: amounts.total,
        paid: input.paid,
        change_due: Math.max(0, input.paid - amounts.total),
        payment_method: input.paymentMethod,
        payment_allocations: input.paymentAllocations ? JSON.stringify(input.paymentAllocations) : null,
        customer_name: resolvedOpenBillCustomerName(input.customerName, sale.customer_name),
        status: 'completed',
        sold_at: occurredAt,
      })
      if (updated === null) throw new CheckoutError({ kind: 'sale-not-found', saleId: sale.id })
      const items = await new SaleItemRepository(tx).replaceActiveSnapshots(sale.id, lines)
      await applySaleStock(tx, stock, this.syncProductStock)
      await createSaleCashflow(tx, updated, occurredAt)
      if (input.evidence) {
        await createPaymentEvidence({
          saleId: updated.id,
          paymentMethod: input.evidence.paymentMethod ?? input.paymentMethod as 'qris' | 'transfer' | 'edc',
          amount: input.evidence.amount ?? updated.total,
          photo: input.evidence.photo,
          storeId: input.evidence.storeId,
          deviceId: input.evidence.deviceId,
          merchantReference: input.evidence.merchantReference,
        }, tx)
      }
      return { sale: updated, items }
    })
    await persist()
    return result
  }
}
