import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';

import { LoginComponent } from './login.component';
import { DialogService } from '../../../services/dialog.service';
import { controlesSinNombre } from '../../../testing/accessible-name';

// El diálogo solo muestra errores: nunca bloquea un flujo de éxito.
const dialogoStub = {
  success: () => undefined,
  error: () => undefined,
  fatalError: () => undefined,
  info: () => undefined,
};

describe('LoginComponent accesibilidad', () => {
  let fixture: ComponentFixture<LoginComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [LoginComponent, NoopAnimationsModule],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: DialogService, useValue: dialogoStub },
      ],
    }).compileComponents();
    fixture = TestBed.createComponent(LoginComponent);
    fixture.detectChanges();
    await fixture.whenStable();
  });

  it('no deja controles sin nombre accesible', () => {
    const sinNombre = controlesSinNombre(fixture.nativeElement as Element);
    expect(sinNombre).toEqual([]);
  });

  it('salir del usuario en el acceso no pide disponibilidad', () => {
    const httpMock = TestBed.inject(HttpTestingController);
    const campo = fixture.nativeElement.querySelector(
      'input#username',
    ) as HTMLInputElement;
    expect(campo).toBeTruthy();
    campo.value = 'usuarioexistente';
    campo.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    campo.dispatchEvent(new Event('blur'));
    fixture.detectChanges();
    httpMock.expectNone('/api/auth/check/username');
    httpMock.verify();
  });

  it('muestra el "*" obligatorio fuera del nombre accesible', () => {
    const raiz = fixture.nativeElement as Element;
    const campo = raiz.querySelector('input#username') as HTMLInputElement;
    expect(campo).toBeTruthy();
    expect(campo.getAttribute('aria-label')).toBe('Usuario / Email');
    expect(campo.getAttribute('aria-label')).not.toContain('*');
    expect(campo.hasAttribute('required')).toBeTrue();
    // El "*" visible lleva aria-hidden para no entrar en el nombre.
    const marca = campo.parentElement?.querySelector(
      'span[aria-hidden="true"]',
    );
    expect(marca?.textContent).toContain('*');
  });
});
