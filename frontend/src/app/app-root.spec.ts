import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { Router, provideRouter } from '@angular/router';

import { AppComponent } from './app.component';
import { HeaderComponent } from './components/header/header.component';
import { DialogService } from './services/dialog.service';
import { routes } from './app.routes';

// The token key mirrors the login flow (login.component stores 'authToken').
const TOKEN_KEY = 'authToken';
const TOKEN = 'test-token';

// Header and dashboard render above this stub; only its method shapes matter.
const dialogStub = {
  success: () => undefined,
  error: () => undefined,
  fatalError: () => undefined,
  info: () => undefined,
};

function configureShell() {
  TestBed.configureTestingModule({
    imports: [AppComponent],
    providers: [
      provideHttpClient(),
      provideHttpClientTesting(),
      provideRouter(routes),
      { provide: DialogService, useValue: dialogStub },
    ],
  });
}

describe('root route', () => {
  beforeEach(() => {
    localStorage.clear();
    configureShell();
  });

  afterEach(() => {
    localStorage.clear();
  });

  it('sends / to the dashboard when a token is stored', async () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);
    const router = TestBed.inject(Router);

    await router.navigate(['/']);

    expect(router.url).toBe('/dashboard');
  });

  it('sends / to the login when no token is stored', async () => {
    const router = TestBed.inject(Router);

    await router.navigate(['/']);

    expect(router.url).toBe('/auth/login');
  });
});

describe('AppComponent shell', () => {
  beforeEach(() => {
    localStorage.clear();
    configureShell();
  });

  afterEach(() => {
    localStorage.clear();
  });

  it('hides the header on the public /privacy route', async () => {
    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const router = TestBed.inject(Router);

    await router.navigate(['/privacy']);
    fixture.detectChanges();

    expect(fixture.componentInstance.showLayout).toBeFalse();
    expect(
      fixture.nativeElement.querySelector('app-header'),
    ).toBeNull();
  });

  it('shows the header on a private route when a token is stored', async () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);
    const fixture = TestBed.createComponent(AppComponent);
    fixture.detectChanges();
    const router = TestBed.inject(Router);

    await router.navigate(['/dashboard']);
    fixture.detectChanges();

    expect(fixture.componentInstance.showLayout).toBeTrue();
    expect(
      fixture.nativeElement.querySelector('app-header'),
    ).not.toBeNull();
  });
});

describe('HeaderComponent on public routes', () => {
  beforeEach(() => {
    localStorage.clear();
    TestBed.configureTestingModule({
      imports: [HeaderComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter(routes),
        { provide: DialogService, useValue: dialogStub },
      ],
    });
  });

  afterEach(() => {
    localStorage.clear();
  });

  it('requests no profile on /privacy without a session', async () => {
    const router = TestBed.inject(Router);
    await router.navigate(['/privacy']);

    const fixture = TestBed.createComponent(HeaderComponent);
    fixture.detectChanges();

    TestBed.inject(HttpTestingController).verify();
  });

  it('requests the profile once on a private route with a session', async () => {
    localStorage.setItem(TOKEN_KEY, TOKEN);
    const router = TestBed.inject(Router);
    await router.navigate(['/dashboard']);

    const fixture = TestBed.createComponent(HeaderComponent);
    fixture.detectChanges();

    const httpMock = TestBed.inject(HttpTestingController);
    const req = httpMock.expectOne('/api/user');
    expect(req.request.method).toBe('GET');
    req.flush({ success: true, data: { name: 'Ada' } });
    expect(fixture.componentInstance).toBeTruthy();
  });
});
