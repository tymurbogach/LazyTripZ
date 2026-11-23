import { HttpInterceptorFn, HttpErrorResponse, HttpRequest } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';

function isLoginRequest(req: HttpRequest<unknown>): boolean {
  return req.url === '/api/auth/login' || req.url.endsWith('/api/auth/login');
}

function isPublicRoute(url: string): boolean {
  const path = url.split(/[?#]/)[0];
  return path === '/privacy' || path.startsWith('/privacy/') || path.startsWith('/auth');
}

export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const router = inject(Router);
  const token = localStorage.getItem('authToken');

  if (token) {
    req = req.clone({
      headers: req.headers.set('Authorization', `Bearer ${token}`)
    });
  }

  return next(req).pipe(
    catchError((error: HttpErrorResponse) => {
      if (error.status === 401 && !isLoginRequest(req) && !isPublicRoute(router.url)) {
        localStorage.removeItem('authToken');
        router.navigate(['/auth/login']);
      }
      return throwError(() => error);
    })
  );
};
