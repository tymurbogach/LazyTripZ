import { Component, DestroyRef, inject, OnInit } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonModule } from '@angular/common';
import { RouterModule } from '@angular/router';
import { MatIconModule } from '@angular/material/icon';
import { DiaryService } from '../../services/diary.service';
import { TripService } from '../../services/trip.service';
import { DialogService } from '../../services/dialog.service';
import { Trip, Diary } from '../../interfaces/response.interface';
import { AddDiaryModalComponent } from './add-diary-modal/add-diary-modal.component';
import { EditDiaryModalComponent } from './edit-diary-modal/edit-diary-modal.component';
import { SpinnerComponent } from '../utilities/spinner/spinner.component';
import { debounceTime, distinctUntilChanged, finalize, firstValueFrom, forkJoin, map } from 'rxjs';
import { OptionsDiaryComponent } from './options-diary/options-diary.component';
import { mensajeError } from '../../utils/error-mensaje';

@Component({
  selector: 'app-diaries',
  standalone: true,
  imports: [
    CommonModule, 
    RouterModule, 
    MatIconModule, 
    AddDiaryModalComponent,
    SpinnerComponent,
    OptionsDiaryComponent,
    EditDiaryModalComponent
  ],
  templateUrl: './diaries.component.html'
})
export class DiariesComponent implements OnInit {
  private readonly destroyRef = inject(DestroyRef);
  diaries: Diary[] = [];
  isLoading: boolean = false;
  showAddModal: boolean = false;
  showEditModal: boolean = false;
  diaryToEdit: Diary | null = null;
  selectedTripId: number = 0;

  constructor(
    private diaryService: DiaryService,
    private tripService: TripService,
    private dialogService: DialogService
  ) {}

  ngOnInit(): void {
    this.loadDiaries();
  }

  // Extrae el primer mensaje de validación del 422 para mostrarlo tal cual.
  private mensajeError(err: { error?: { message?: string; data?: unknown } }, defecto: string): string {
    return mensajeError(err, defecto);
  }

  private loadDiaries(): void {
    this.isLoading = true;
    this.diaries = [];

    this.tripService.getTrips()
      .pipe(
        debounceTime(0),
        distinctUntilChanged(),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: (trips: Trip[]) => {
          if (trips.length === 0) {
            this.dialogService.error('No tienes viajes para mostrar diarios');
            return;
          }

          // Para cada viaje, obtenemos sus diarios
          const peticiones = trips.map((trip: Trip) =>
            this.diaryService.getDiariesFromTrip(trip.id).pipe(
              map(diaries =>
                (diaries || []).map(diary => ({
                  ...diary,
                  trip_name: trip.name,
                  date: diary.date ? new Date(diary.date) : new Date()
                }))
              )
            )
          );

          firstValueFrom(forkJoin(peticiones))
            .then((diaryArrays: Diary[][]) => {
              // Aplanamos el array de arrays de diarios
              this.diaries = diaryArrays.flat();
              this.isLoading = false;
            })
            .catch(error => {
              console.error('Error loading diaries:', error);
              this.dialogService.error('Error al cargar los diarios');
            });
        },
        error: (error) => {
          console.error('Error loading trips:', error);
          this.dialogService.error('Error al cargar los viajes');
        }
      });
  }

  addDiary(): void {
    this.tripService.getTrips().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (trips: Trip[]) => {
        if (trips.length === 0) {
          this.dialogService.error('No tienes viajes para añadir diarios');
          return;
        }
        this.showAddModal = true;
      },
      error: (error) => {
        console.error('Error loading trips:', error);
        this.dialogService.error('Error al cargar los viajes');
      }
    });
  }

  onDiaryAdded(formData: FormData): void {
    const tripId = formData.get('tripId');
    if (!tripId) {
      this.dialogService.error('Error: No se ha seleccionado un viaje');
      return;
    }
    
    this.diaryService.createDiary(Number(tripId), formData)
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.showAddModal = false)
      )
      .subscribe({
        next: () => {
          this.dialogService.success('Diario añadido correctamente');
          this.loadDiaries();
        },
        error: (error) => {
          console.error('Error adding diary:', error);
          this.dialogService.error(this.mensajeError(error, 'Error al añadir el diario'));
        }
      });
  }

  editDiary(diary: Diary): void {
    this.diaryToEdit = diary;
    this.showEditModal = true;
  }

  onDiaryUpdated(event: { tripId: number; diaryId: number; formData: FormData }): void {
    this.diaryService.updateDiary(event.tripId, event.diaryId, event.formData)
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => { this.showEditModal = false; }))
      .subscribe({
        next: () => {
          this.dialogService.success('Diario actualizado correctamente');
          this.loadDiaries();
        },
        error: (error) => {
          this.dialogService.error(this.mensajeError(error, 'Error al actualizar el diario'));
        }
      });
  }

  deleteDiary(diary: Diary): void {
    if (diary.id && diary.trip_id) {
      this.diaryService.deleteDiary(diary.trip_id, diary.id)
        .pipe(
          takeUntilDestroyed(this.destroyRef),
          finalize(() => this.loadDiaries())
        )
        .subscribe({
          next: () => {
            this.dialogService.success('Diario eliminado correctamente');
          },
          error: (error) => {
            console.error('Error deleting diary:', error);
            this.dialogService.error('Error al eliminar el diario');
          }
        });
    }
  }
} 