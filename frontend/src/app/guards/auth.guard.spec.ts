import { TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';

import { authGuard } from './auth.guard';

// The token key mirrors the login flow (login.component stores 'authToken').
const TOKEN_KEY = 'authToken';

describe('authGuard', () => {
  let router: { navigate: jasmine.Spy };

  beforeEach(() => {
    localStorage.clear();
    router = { navigate: jasmine.createSpy('navigate') };

    TestBed.configureTestingModule({
      providers: [{ provide: Router, useValue: router }],
    });
  });

  afterEach(() => {
    localStorage.clear();
  });

  it('lets the user through when a token is stored', () => {
    localStorage.setItem(TOKEN_KEY, 'test-token');

    const result = TestBed.runInInjectionContext(() => authGuard());

    expect(result).toBeTrue();
    expect(router.navigate).not.toHaveBeenCalled();
  });

  it('redirects to the login when no token is stored', () => {
    const result = TestBed.runInInjectionContext(() => authGuard());

    expect(result).toBeFalse();
    expect(router.navigate).toHaveBeenCalledWith(['/auth/login']);
  });
});
