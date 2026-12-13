import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { ORDER_STATUS, Order } from '../../models/order';
import { AuthService } from '../../services/auth.service';
import { CartService } from '../../services/cart.service';
import { OrderService } from '../../services/order.service';
import { getRequestError } from '../../shared/form-messages';

// Detail of an order: products, units, prices, shipping address and payment method (RF27).
// The same page is the confirmation after paying, with the last step marked (RF25, RI8):
// Stripe sends the customer back here with the id of the payment session (RF22)
@Component({
  selector: 'app-order-detail',
  imports: [RouterLink, CurrencyPipe, DatePipe],
  templateUrl: './order-detail.html',
})
export class OrderDetail {
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private orderService = inject(OrderService);
  private auth = inject(AuthService);
  private cart = inject(CartService);

  protected readonly status = ORDER_STATUS;
  // true in /pedido-confirmado/..., false in Mis pedidos
  protected readonly isConfirmation = this.route.snapshot.data['confirmation'] === true;

  protected order = signal<Order | null>(null);
  protected isLoading = signal(true);
  protected notFound = signal(false);
  protected errorMessage = signal('');

  constructor() {
    this.route.paramMap.subscribe((params) => {
      const sessionId = this.route.snapshot.queryParamMap.get('session_id');
      if (this.isConfirmation && sessionId) {
        this.confirmPayment(sessionId);
      } else {
        this.loadOrder(params.get('orderNumber') ?? '');
      }
    });
  }

  private loadOrder(orderNumber: string): void {
    this.isLoading.set(true);
    this.orderService.getOrder(orderNumber).subscribe({
      next: (order) => this.showOrder(order),
      error: (error: HttpErrorResponse) => this.showError(error),
    });
  }

  // Back from Stripe: the server checks the payment with Stripe (RS14). If it was paid, the cart
  // is emptied. The session id is then removed from the address
  private confirmPayment(sessionId: string): void {
    this.isLoading.set(true);
    this.orderService.confirmPayment(sessionId).subscribe({
      next: (order) => {
        if (order.status === 'paid') {
          this.cart.clear();
        }
        this.showOrder(order);
        this.router.navigate([], { relativeTo: this.route, queryParams: {}, replaceUrl: true });
      },
      error: (error: HttpErrorResponse) => this.showError(error),
    });
  }

  private showOrder(order: Order): void {
    this.order.set(order);
    this.isLoading.set(false);
  }

  private showError(error: HttpErrorResponse): void {
    // The server session has expired: log in again and come back to this page
    if (error.status === 401) {
      this.auth.loadSession().subscribe(() => {
        this.router.navigate(['/iniciar-sesion'], { queryParams: { returnUrl: this.router.url } });
      });
      return;
    }
    // 404: the order does not exist or belongs to another customer (RS7)
    if (error.status === 404) {
      this.notFound.set(true);
    } else {
      this.errorMessage.set(getRequestError(error));
    }
    this.isLoading.set(false);
  }
}
