import { inject } from '@angular/core';
import { Router, UrlTree } from '@angular/router';

export const rootRedirectGuard = (): UrlTree => {
  const router = inject(Router);
  const token = localStorage.getItem('authToken');
  return router.parseUrl(token ? '/dashboard' : '/auth/login');
};
