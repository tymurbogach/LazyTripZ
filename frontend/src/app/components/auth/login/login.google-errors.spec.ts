import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';

import { LoginComponent } from './login.component';
import { DialogService } from '../../../services/dialog.service';

// Cada código de Google (?err=...) muestra su propio aviso claro en español.
const dialogoStub = {
  success: () => undefined,
  error: (..._args: unknown[]) => undefined,
  fatalError: () => undefined,
  info: () => undefined,
};

describe('LoginComponent errores de Google', () => {
  // Lo lee el getter del stub en cada acceso: cada componente ve su código.
  const parametro: { err: string | null } = { err: null };

  beforeEach(async () => {
    dialogoStub.error = jasmine.createSpy('error');
    parametro.err = null;

    await TestBed.configureTestingModule({
      imports: [LoginComponent, NoopAnimationsModule],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: ActivatedRoute,
          useValue: {
            snapshot: {
              get queryParamMap() {
                return convertToParamMap(parametro.err ? { err: parametro.err } : {});
              },
            },
          },
        },
        { provide: DialogService, useValue: dialogoStub },
      ],
    }).compileComponents();
  });

  function creaComponente(codigo: string | null): ComponentFixture<LoginComponent> {
    parametro.err = codigo;
    const fixture = TestBed.createComponent(LoginComponent);
    fixture.detectChanges();
    return fixture;
  }

  function dialogoError(): jasmine.Spy {
    return dialogoStub.error as unknown as jasmine.Spy;
  }

  it('cada codigo conocido muestra su propio aviso', () => {
    const mensajes = new Map<string, string>();
    for (const codigo of ['googleEmailNotVerified', 'googleAccountMismatch', 'googleAuthFailed']) {
      dialogoError().calls.reset();
      creaComponente(codigo);
      expect(dialogoError()).toHaveBeenCalledTimes(1);
      const mensaje = String(dialogoError().calls.mostRecent().args[0] ?? '');
      expect(mensaje.length).toBeGreaterThan(0);
      mensajes.set(codigo, mensaje);
    }
    // Tres códigos, tres avisos distintos: el mapeo distingue cada caso.
    expect(new Set(mensajes.values()).size).toBe(3);
    TestBed.inject(HttpTestingController).verify();
  });

  it('sin parametro err no muestra aviso', () => {
    creaComponente(null);
    expect(dialogoError()).not.toHaveBeenCalled();
    TestBed.inject(HttpTestingController).verify();
  });

  it('un codigo desconocido no muestra aviso', () => {
    creaComponente('codigoInventado');
    expect(dialogoError()).not.toHaveBeenCalled();
    TestBed.inject(HttpTestingController).verify();
  });
});
