import { CurrencyPipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Observable, catchError, of, switchMap, tap } from 'rxjs';
import { productUrl } from '../../models/product';
import { CartLine, CartService } from '../../services/cart.service';
import { OrderService } from '../../services/order.service';
import { getRequestError } from '../../shared/form-messages';

// Cart page: change units, remove products and see the shipping costs and the total
// without reloading the page (RF17, RF19). Stripe sends the customer back here if they
// cancel the payment: the order is cancelled and the products are still in the cart (RF23)
@Component({
  selector: 'app-cart',
  imports: [RouterLink, CurrencyPipe],
  templateUrl: './cart.html',
})
export class Cart implements OnInit {
  protected cart = inject(CartService);
  private orderService = inject(OrderService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  protected readonly productUrl = productUrl;

  protected isLoading = signal(true);
  // Changes found when checking the cart with the shop (prices, stock, withdrawn products)
  protected notices = signal<string[]>([]);
  protected errorMessage = signal('');
  // What happened with the order when coming back from the Stripe page
  protected paymentMessage = signal('');

  // The cart is checked with the current data of the shop before showing it,
  // after cancelling the order if the customer comes back from Stripe without paying
  ngOnInit(): void {
    this.cancelPaymentIfNeeded()
      .pipe(switchMap(() => this.cart.refresh()))
      .subscribe({
        next: (notices) => {
          this.notices.set(notices);
          this.isLoading.set(false);
        },
        error: (error: HttpErrorResponse) => {
          this.errorMessage.set(getRequestError(error));
          this.isLoading.set(false);
        },
      });
  }

  protected changeQuantity(line: CartLine, value: string, input: HTMLInputElement): void {
    this.cart.setQuantity(line.productId, Number(value));
    // The field shows the corrected value if it was out of range
    input.value = String(this.cart.quantityOf(line.productId));
  }

  protected remove(line: CartLine): void {
    this.cart.remove(line.productId);
  }

  // Back from Stripe with ?pago=cancelado&pedido=MK-...: the server closes the payment page and
  // cancels the order, which returns the stock (RF23)
  private cancelPaymentIfNeeded(): Observable<unknown> {
    const params = this.route.snapshot.queryParamMap;
    const orderNumber = params.get('pedido');
    if (params.get('pago') !== 'cancelado' || !orderNumber) {
      return of(null);
    }
    // The address is cleaned so that reloading the page does not repeat it
    this.router.navigate([], { relativeTo: this.route, queryParams: {}, replaceUrl: true });
    return this.orderService.cancelPayment(orderNumber).pipe(
      tap((order) => {
        if (order.status === 'paid') {
          // It was paid just before cancelling
          this.cart.clear();
          this.paymentMessage.set(`El pedido ${order.orderNumber} ya está pagado. Puedes verlo en Mis pedidos.`);
        } else {
          this.paymentMessage.set(
            `Has cancelado el pago. El pedido ${order.orderNumber} se ha cancelado y tus productos siguen en el carrito.`,
          );
        }
      }),
      catchError((error: HttpErrorResponse) => {
        this.paymentMessage.set(getRequestError(error));
        return of(null);
      }),
    );
  }
}
