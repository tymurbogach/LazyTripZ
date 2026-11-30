import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';
import { of } from 'rxjs';

import { AddDiaryModalComponent } from './add-diary-modal/add-diary-modal.component';
import { EditDiaryModalComponent } from './edit-diary-modal/edit-diary-modal.component';
import { TripService } from '../../services/trip.service';

// Los modales del diario son diálogos reales: rol, foco y Escape.
describe('Modales del diario como diálogos', () => {
  const viajesStub = { getTrips: () => of([]) };

  describe('añadir', () => {
    let fixture: ComponentFixture<AddDiaryModalComponent>;

    beforeEach(async () => {
      await TestBed.configureTestingModule({
        imports: [AddDiaryModalComponent, NoopAnimationsModule],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          { provide: TripService, useValue: viajesStub },
        ],
      }).compileComponents();
      fixture = TestBed.createComponent(AddDiaryModalComponent);
      fixture.componentInstance.isOpen = true;
      fixture.detectChanges();
    });

    it('expone rol de diálogo y atrapa el foco', () => {
      const dialogo = fixture.nativeElement.querySelector(
        '[role="dialog"]',
      ) as HTMLElement;
      expect(dialogo).toBeTruthy();
      expect(dialogo.getAttribute('aria-modal')).toBe('true');
      const titulo = dialogo.getAttribute('aria-labelledby') ?? '';
      expect(titulo).not.toBe('');
      expect(dialogo.querySelector(`#${titulo}`)?.textContent).toContain(
        'Añadir Diario',
      );
      expect(
        dialogo.hasAttribute('cdktrapfocus') ||
          dialogo.hasAttribute('cdkTrapFocus'),
      ).toBeTrue();
    });

    it('Escape cierra el modal', () => {
      let cerrado = false;
      fixture.componentInstance.close.subscribe(() => (cerrado = true));
      const dialogo = fixture.nativeElement.querySelector(
        '[role="dialog"]',
      ) as HTMLElement;
      dialogo.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      );
      fixture.detectChanges();
      expect(cerrado).toBeTrue();
    });
  });

  describe('editar', () => {
    let fixture: ComponentFixture<EditDiaryModalComponent>;

    beforeEach(async () => {
      await TestBed.configureTestingModule({
        imports: [EditDiaryModalComponent, NoopAnimationsModule],
        providers: [provideHttpClient(), provideHttpClientTesting()],
      }).compileComponents();
      fixture = TestBed.createComponent(EditDiaryModalComponent);
      fixture.componentInstance.isOpen = true;
      fixture.componentInstance.diary = {
        id: 1,
        trip_id: 2,
        description: 'Una descripción válida',
        date: new Date(),
      } as never;
      fixture.detectChanges();
    });

    it('expone rol de diálogo y Escape lo cierra', () => {
      let cerrado = false;
      fixture.componentInstance.close.subscribe(() => (cerrado = true));
      const dialogo = fixture.nativeElement.querySelector(
        '[role="dialog"]',
      ) as HTMLElement;
      expect(dialogo).toBeTruthy();
      expect(dialogo.getAttribute('aria-modal')).toBe('true');
      const titulo = dialogo.getAttribute('aria-labelledby') ?? '';
      expect(
        fixture.nativeElement.querySelector(`#${titulo}`)?.textContent,
      ).toContain('Editar entrada');
      dialogo.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      );
      fixture.detectChanges();
      expect(cerrado).toBeTrue();
    });
  });
});
