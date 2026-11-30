import { TestBed } from '@angular/core/testing';
import {
  HttpClient,
  provideHttpClient,
  withInterceptors,
} from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { Router } from '@angular/router';

import { authInterceptor } from '../auth.interceptor';

// The token key mirrors the login flow (login.component stores 'authToken').
const TOKEN_KEY = 'authToken';
const TOKEN = 'test-token';

describe('authInterceptor', () => {
  let http: HttpClient;
  let httpMock: HttpTestingController;
  let router: { url: string; navigate: jasmine.Spy };

  beforeEach(() => {
    localStorage.clear();
    router = { url: '/dashboard', navigate: jasmine.createSpy('navigate') };

    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(withInterceptors([authInterceptor])),
        provideHttpClientTesting(),
        { provide: Router, useValue: router },
      ],
    });

    http = TestBed.inject(HttpClient);
    httpMock = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    httpMock.verify();
    localStorage.clear();
  });

  it('adds the Authorization Bearer header to each request when a token is stored', () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);

    http.get('/api/trips').subscribe();

    const req = httpMock.expectOne('/api/trips');
    expect(req.request.headers.get('Authorization')).toBe(`Bearer ${TOKEN}`);
    req.flush({});
  });

  it('does NOT add Authorization to Nominatim requests even with a token stored', () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);

    http
      .get('https://nominatim.openstreetmap.org/search?q=paris&format=json')
      .subscribe();

    const req = httpMock.expectOne(
      'https://nominatim.openstreetmap.org/search?q=paris&format=json',
    );
    expect(req.request.headers.get('Authorization')).toBeNull();
    req.flush([]);
  });

  it('does NOT redirect nor clear the token on a 401 from the login request', () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);

    http
      .post('/api/auth/login', {})
      .subscribe({ next: () => {}, error: () => {} });

    const req = httpMock.expectOne('/api/auth/login');
    req.flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(router.navigate).not.toHaveBeenCalled();
    expect(localStorage.getItem(TOKEN_KEY)).toBe(TOKEN);
  });

  it('does NOT redirect on a 401 from another request while the current route is public', () => {
    router.url = '/privacy';

    http.get('/api/trips').subscribe({ next: () => {}, error: () => {} });

    const req = httpMock.expectOne('/api/trips');
    req.flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(router.navigate).not.toHaveBeenCalled();
  });

  it('does NOT redirect on a 401 while the current route is under /auth', () => {
    router.url = '/auth/login';

    http.get('/api/user').subscribe({ next: () => {}, error: () => {} });

    const req = httpMock.expectOne('/api/user');
    req.flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(router.navigate).not.toHaveBeenCalled();
  });

  it('redirects to login and clears the token on a 401 from a private route', () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);
    router.url = '/dashboard';

    http.get('/api/trips').subscribe({ next: () => {}, error: () => {} });

    const req = httpMock.expectOne('/api/trips');
    req.flush({}, { status: 401, statusText: 'Unauthorized' });

    expect(localStorage.getItem(TOKEN_KEY)).toBeNull();
    expect(router.navigate).toHaveBeenCalledWith(['/auth/login']);
  });
});
