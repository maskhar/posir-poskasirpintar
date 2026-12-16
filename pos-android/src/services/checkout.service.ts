import type { Db } from '@/db/types'
import { persist } from '@/db/sqlite'
import { nowMs } from '@/lib/datetime'
import { SaleItemRepository } from '@/repositories/saleItem.repo'
import { SaleRepository } from '@/repositories/sale.repo'
import { CashierSessionRepository } from '@/repositories/cashierSession.repo'
import {
  assertPayment,
  assertCashierSession,
  CheckoutError,
  saleAmounts,
  type CheckoutInput,
  type CheckoutResult,
  type CompleteOpenBillInput,
  type HoldOpenBillInput,
  type OpenBillAccessInput,
  type ReholdOpenBillInput,
} from '@/services/checkout.contract'
import { OpenBillService } from '@/services/openBill.service'
import { prepareCloudCheckout } from '@/services/checkoutPolicy'
import { createPaymentEvidence } from '@/services/paymentEvidence.service'
import { materializeManualLines } from '@/services/manualCartItems'
import { assertValidModifiersForSale } from '@/services/modifierSelection'
import {
  applySaleStock,
  createSaleCashflow,
  validateSaleStock,
} from '@/services/saleCompletion.service'

export {
  CheckoutError,
  type CheckoutInput,
  type CheckoutLine,
  type CheckoutResult,
  type CompleteOpenBillInput,
  type HoldOpenBillInput,
  type OpenBillAccessInput,
  type OpenBillLabelInput,
  type PaymentInput,
  type ReholdOpenBillInput,
} from '@/services/checkout.contract'

export class CheckoutService {
  private readonly openBills: OpenBillService

  constructor(
    private readonly db: Db,
    private readonly syncProductStock = true,
    private readonly ensureAuthoritativePull?: () => Promise<boolean>,
  ) {
    this.openBills = new OpenBillService(db, syncProductStock, ensureAuthoritativePull)
  }

  async checkout(input: CheckoutInput): Promise<CheckoutResult> {
    try { await assertValidModifiersForSale(this.db, input.lines) }
    catch (error) { throw new CheckoutError({ kind: 'invalid-input', reason: error instanceof Error ? error.message : 'Variasi produk belum valid.' }) }
    const amounts = saleAmounts(input.lines, input.discount, input.checkoutPricing)
    assertPayment(input, amounts.total)
    assertCashierSession(input)
    if (input.devicePrefix.trim().length === 0) {
      throw new CheckoutError({ kind: 'invalid-input', reason: 'Prefix perangkat wajib diisi' })
    }
    const offlineProtected = !this.syncProductStock
      ? await prepareCloudCheckout(this.db, this.ensureAuthoritativePull)
      : false
    const occurredAt = nowMs()
    const result = await this.db.transaction(async (tx) => {
      const activeSession = await new CashierSessionRepository(tx).current()
      if (activeSession?.id !== input.sessionId) throw new CheckoutError({ kind: 'session-required' })
      const lines = await materializeManualLines(tx, input.lines)
      const stock = await validateSaleStock(tx, lines, offlineProtected)
      const sales = new SaleRepository(tx)
      const sale = await sales.create({
        session_id: input.sessionId ?? null,
        number: await sales.nextNumber(input.devicePrefix, occurredAt),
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
        status: 'completed',
        open_bill_label: null,
        customer_name: input.customerName?.trim() || null,
        void_reason: null,
        voided_at: null,
        void_approval_method: null,
        voided_by_name_snapshot: null,
        void_approver_name_snapshot: null,
        cash_returned_amount: 0,
        opened_at: null,
        origin_device_id: null,
        sold_at: occurredAt,
      })
      const items = await new SaleItemRepository(tx).createSnapshots(sale.id, lines)
      await applySaleStock(tx, stock, this.syncProductStock)
      await createSaleCashflow(tx, sale, occurredAt)
      if (input.evidence) {
        await createPaymentEvidence({
          saleId: sale.id,
          paymentMethod: input.evidence.paymentMethod ?? input.paymentMethod as 'qris' | 'transfer' | 'edc',
          amount: input.evidence.amount ?? sale.total,
          photo: input.evidence.photo,
          storeId: input.evidence.storeId,
          deviceId: input.evidence.deviceId,
          merchantReference: input.evidence.merchantReference,
        }, tx)
      }
      return { sale, items }
    })
    await persist()
    return result
  }

  hold(input: HoldOpenBillInput): Promise<CheckoutResult> {
    return this.openBills.hold(input)
  }

  viewOpenBill(saleId: string): Promise<CheckoutResult> {
    return this.openBills.view(saleId)
  }

  resume(input: OpenBillAccessInput): Promise<CheckoutResult> {
    return this.openBills.resume(input)
  }

  rehold(input: ReholdOpenBillInput): Promise<CheckoutResult> {
    return this.openBills.rehold(input)
  }

  discard(input: OpenBillAccessInput): Promise<void> {
    return this.openBills.discard(input)
  }

  completeOpenBill(input: CompleteOpenBillInput): Promise<CheckoutResult> {
    return this.openBills.complete(input)
  }
}
